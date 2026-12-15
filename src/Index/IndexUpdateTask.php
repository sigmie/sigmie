<?php

declare(strict_types=1);

namespace Sigmie\Index;

use Carbon\Carbon;
use RuntimeException;
use Sigmie\Base\APIs\Count;
use Sigmie\Base\APIs\Reindex;
use Sigmie\Base\Contracts\ElasticsearchConnection;
use Sigmie\Base\ElasticsearchException;
use Throwable;

class IndexUpdateTask
{
    use Actions;
    use Count;
    use Reindex;

    protected string $task;

    public function __construct(
        ElasticsearchConnection $elasticsearchConnection,
        public readonly string $source,
        public readonly string $dest,
        public readonly string $oldAlias,
        public readonly string $newAlias,
        public readonly ?int $requestedReplicas,
        public readonly ?string $requestedRefresh = null,
        ?string $task = null,
        private readonly array $deferredBlocks = [],
        private readonly bool $sourceWasWriteBlocked = false,
        private readonly ?string $finalPipeline = null,
        private readonly bool $ownsUpdateLock = false,
        int $batchSize = 1000,
    ) {
        $this->setElasticsearchConnection($elasticsearchConnection);

        $task ??= $this->reindexAPICall($source, $dest, waitForCompletion: false, pipeline: '_none', batchSize: $batchSize)->json('task');

        if (! is_string($task) || $task === '') {
            throw new RuntimeException('Reindex did not return a task ID.');
        }

        $this->task = $task;
    }

    public function pack(): array
    {
        $packed = [
            'source' => $this->source,
            'dest' => $this->dest,
            'old_alias' => $this->oldAlias,
            'new_alias' => $this->newAlias,
            'requested_replicas' => $this->requestedReplicas,
            'task' => $this->task,
        ];

        if ($this->requestedRefresh !== null) {
            $packed['requested_refresh'] = $this->requestedRefresh;
        }

        if ($this->deferredBlocks !== []) {
            $packed['deferred_blocks'] = $this->deferredBlocks;
        }

        if ($this->sourceWasWriteBlocked) {
            $packed['source_was_write_blocked'] = true;
        }

        if ($this->finalPipeline !== null) {
            $packed['final_pipeline'] = $this->finalPipeline;
        }

        if ($this->ownsUpdateLock) {
            $packed['owns_update_lock'] = true;
        }

        return $packed;
    }

    public static function unpack(ElasticsearchConnection $connection, array $packed): static
    {
        $task = $packed['task'] ?? null;
        if (! is_string($task) || $task === '') {
            throw new RuntimeException('Packed index update is missing its task ID.');
        }

        $source = self::requirePackedName($packed, 'source');
        $dest = self::requirePackedName($packed, 'dest');
        $oldAlias = self::requirePackedName($packed, 'old_alias');
        $newAlias = self::requirePackedName($packed, 'new_alias');

        if ($source === $dest
            || mb_strtolower($source, 'UTF-8') !== $source
            || mb_strtolower($dest, 'UTF-8') !== $dest
            || in_array($oldAlias, [$source, $dest], true)
            || in_array($newAlias, [$source, $dest], true)) {
            throw new RuntimeException('Packed update requires distinct physical indices and separate aliases.');
        }

        $ownsUpdateLock = $packed['owns_update_lock'] ?? false;
        if (! is_bool($ownsUpdateLock)) {
            throw new RuntimeException('Invalid packed update lock ownership.');
        }

        $requestedReplicas = $packed['requested_replicas'] ?? null;
        if ($requestedReplicas !== null) {
            if (is_int($requestedReplicas) && $requestedReplicas >= 0) {
                // Valid non-negative integer.
            } elseif (is_string($requestedReplicas) && preg_match('/^\d+$/D', $requestedReplicas) === 1) {
                $requestedReplicas = (int) $requestedReplicas;
            } else {
                throw new RuntimeException('Invalid update replica count.');
            }
        }

        $requestedRefresh = $packed['requested_refresh'] ?? null;
        if ($requestedRefresh !== null) {
            if (is_int($requestedRefresh)) {
                $requestedRefresh = (string) $requestedRefresh;
            } elseif (! is_string($requestedRefresh)) {
                throw new RuntimeException('Invalid packed update refresh interval.');
            }
        }

        $deferredBlocks = $packed['deferred_blocks'] ?? [];
        if (! is_array($deferredBlocks) || ! array_is_list($deferredBlocks)) {
            throw new RuntimeException('Invalid packed update deferred blocks.');
        }

        foreach ($deferredBlocks as $block) {
            if (! is_string($block) || ! in_array($block, NewIndex::ACCESS_BLOCKS, true)) {
                throw new RuntimeException('Invalid packed update deferred blocks.');
            }
        }

        $sourceWasWriteBlocked = $packed['source_was_write_blocked'] ?? false;
        if (! is_bool($sourceWasWriteBlocked)) {
            throw new RuntimeException('Invalid packed update write block state.');
        }

        $finalPipeline = $packed['final_pipeline'] ?? null;
        if ($finalPipeline !== null && ! is_string($finalPipeline)) {
            throw new RuntimeException('Invalid packed update final pipeline.');
        }

        $instance = new static(
            $connection,
            $source,
            $dest,
            $oldAlias,
            $newAlias,
            $requestedReplicas,
            $requestedRefresh,
            $task,
            $deferredBlocks,
            $sourceWasWriteBlocked,
            $finalPipeline,
            $ownsUpdateLock,
        );
        $instance->assertLiteralName($source);
        $instance->assertLiteralName($dest);
        $instance->assertUpdateAliasName($oldAlias);
        $instance->assertUpdateAliasName($newAlias);

        return $instance;
    }

    private static function requirePackedName(array $packed, string $key): string
    {
        $value = $packed[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new RuntimeException('Update task is missing an index or alias name.');
        }

        return $value;
    }

    private function taskStatus(): array
    {
        try {
            $status = $this->indexAPICall('_tasks/'.$this->task, 'GET')->json();
        } catch (ElasticsearchException $elasticsearchException) {
            // A missing result can reappear on retry. Reopening writes before
            // then would let finish() promote a copy made before those writes.
            $payload = $elasticsearchException->json('completed') === true
                ? $elasticsearchException->toRaw()
                : ($elasticsearchException->json('json.completed') === true ? $elasticsearchException->json('json') : null);
            if (is_array($payload) && $this->matchesReindexTask($payload, $this->source, $this->dest)) {
                $this->restoreSourceWrites();
            }

            throw $elasticsearchException;
        }

        if (! is_array($status) || ! is_bool($status['completed'] ?? null)) {
            throw new RuntimeException('Reindex task status did not report whether it completed.');
        }

        if ($status['completed']) {
            if (! $this->matchesReindexTask($status, $this->source, $this->dest)) {
                throw new RuntimeException('Completed reindex task does not match the packed physical indices.');
            }

            try {
                $this->assertReindexSucceeded($status['response'] ?? null);
            } catch (RuntimeException $runtimeException) {
                $this->restoreSourceWrites();

                throw $runtimeException;
            }
        }

        return $status;
    }

    private function restoreSourceWrites(): void
    {
        if ($this->ownsUpdateLock) {
            $this->releaseUpdate($this->source, $this->dest, $this->sourceWasWriteBlocked);

            return;
        }

        if (! $this->sourceWasWriteBlocked) {
            $this->restoreExternalWrites();
        }
    }

    private function restoreExternalWrites(): void
    {
        $owner = $this->externalOwnerAlias($this->task, $this->dest);
        $lock = $this->updateLock($this->source);
        $index = $this->getIndex($this->source);
        if (! $index instanceof Index || $index->name !== $this->source) {
            return;
        }

        $aliases = $index->raw['aliases'] ?? null;
        if (! is_array($aliases)) {
            throw new RuntimeException('Expected source index aliases.');
        }

        $claimed = count($aliases) === 3
            && array_key_exists($owner, $aliases)
            && array_key_exists($lock, $aliases);

        if (! array_key_exists($this->oldAlias, $aliases)
            || (! $claimed && (count($aliases) !== 1 || ! $this->isWriteBlocked($index->raw ?? [])))) {
            return;
        }

        if (! $claimed) {
            // The source is distinct from every managed update's destination.
            // Reserving its lock here prevents a managed job from blocking writes
            // between the ownership check and the settings change.
            $this->claimExternalLock($owner, $this->source, $lock);
        }

        $this->indexAPICall($owner.'/_settings', 'PUT', ['index' => ['blocks.write' => false]]);
        $this->applyAliasActions($owner, [
            ['remove' => ['index' => $this->source, 'alias' => $owner, 'must_exist' => true]],
            ['remove' => ['index' => $this->source, 'alias' => $lock, 'must_exist' => true]],
        ]);
    }

    private function claimExternalPromotion(): string
    {
        $owner = $this->externalOwnerAlias($this->task, $this->dest);
        $lock = $this->updateLock($this->source);
        $destination = $this->getIndex($this->dest);
        if (! $destination instanceof Index || $destination->name !== $this->dest) {
            throw new RuntimeException('Packed update destination is not a physical index.');
        }

        $aliases = $destination->raw['aliases'] ?? null;
        if (! is_array($aliases)) {
            throw new RuntimeException('Expected destination index aliases.');
        }

        $claimed = count($aliases) === 1 && (($aliases[$lock]['is_write_index'] ?? false) === true);
        if (! $claimed && $aliases !== []) {
            throw new RuntimeException('Packed update destination already serves an alias.');
        }

        $sources = $this->checkRetirementSources(
            [$this->source],
            $this->oldAlias,
            copyDocuments: true,
            owner: $claimed ? $owner : null,
        );
        if (! $this->isWriteBlocked($sources[$this->source] ?? [])) {
            throw new RuntimeException('Source writes must stay blocked until an external update is promoted.');
        }

        if (! $claimed) {
            $this->refreshIndex($this->dest);
            $sourceCount = $this->countAPICall($this->source)->json('count');
            $destCount = $this->countAPICall($this->dest)->json('count');
            if (! is_int($sourceCount) || ! is_int($destCount) || $sourceCount !== $destCount) {
                throw new RuntimeException('External reindex did not copy the full source document count.');
            }

            $this->claimExternalLock($owner, $this->dest, $lock);

            try {
                $rechecked = $this->checkRetirementSources(
                    [$this->source],
                    $this->oldAlias,
                    copyDocuments: false,
                    owner: $owner,
                );
                if (! $this->isWriteBlocked($rechecked[$this->source] ?? [])) {
                    throw new RuntimeException('Source writes reopened before the external update could claim its lock.');
                }
            } catch (Throwable $throwable) {
                try {
                    $this->applyAliasActions($owner, [
                        ['remove' => ['index' => $this->source, 'alias' => $owner, 'must_exist' => true]],
                        ['remove' => ['index' => $this->dest, 'alias' => $lock, 'must_exist' => true]],
                    ]);
                } catch (Throwable) {
                    // Best-effort cleanup so the source lock never leaks on post-claim rejection.
                }

                throw $throwable;
            }
        }

        return $owner;
    }

    private function claimExternalLock(string $owner, string $lockIndex, string $lock): void
    {
        $this->applyAliasActions($owner, [
            ['add' => ['index' => $this->source, 'alias' => $owner, 'is_hidden' => true]],
            ['add' => ['index' => $lockIndex, 'alias' => $lock, 'is_hidden' => true, 'is_write_index' => true]],
        ]);
    }

    public function isCompleted(): bool
    {
        return $this->taskStatus()['completed'];
    }

    public function finish(): AliasedIndex
    {
        return $this->finishUpdate();
    }

    private function finishUpdate(bool $completed = false): AliasedIndex
    {
        $alreadyPromoted = $this->aliasIndices($this->newAlias) === [$this->dest];
        if (! $alreadyPromoted) {
            if (! $completed && ! $this->isCompleted()) {
                throw new RuntimeException('Index update is not completed.');
            }

            $marker = $this->ownsUpdateLock
                ? $this->updateSourceAlias($this->dest)
                : $this->claimExternalPromotion();
            $lock = $this->updateLock($this->source);

            // A promotion retry must still have the original write block.
            $this->restoreReindexSettings($this->dest, $this->requestedReplicas, $this->requestedRefresh, $this->deferredBlocks, $this->finalPipeline);
            try {
                $this->moveAlias(
                    $this->newAlias, [$this->source], $this->dest, $this->oldAlias,
                    pendingAlias: $lock,
                    markRetired: true, sourceMarker: $marker,
                );
            } catch (ElasticsearchException $exception) {
                if ($this->ownsUpdateLock && $exception->getCode() === 404 && ! $this->indexExists($marker)) {
                    $this->releaseUpdate($this->source, $this->dest, $this->sourceWasWriteBlocked);
                }

                throw $exception;
            }
        }

        $this->deleteRetiredIndices([$this->source], $this->dest, retry: $alreadyPromoted);
        $promoted = $this->promotedIndex($this->newAlias, $this->dest);
        $this->restoreMetadataBlocks($this->dest, $this->deferredBlocks, $promoted->raw);

        return $promoted;
    }

    public function waitAndFinish(
        ?Carbon $startPollingAt = null,
        int $maxTries = 100,
    ): void {
        $startPollingAt ??= Carbon::now();
        $tries = 0;

        while (true) {
            // @codeCoverageIgnoreStart
            if (Carbon::now()->isBefore($startPollingAt)) {

                sleep(1);

                continue;
            }

            // @codeCoverageIgnoreEnd

            try {
                $completed = $this->isCompleted();
            } catch (ElasticsearchException $exception) {
                if ($exception->getCode() !== 404 || $exception->json('type') !== 'resource_not_found_exception'
                    || $this->aliasIndices($this->newAlias) !== [$this->dest]) {
                    throw $exception;
                }

                $this->deleteRetiredIndices([$this->source], $this->dest, retry: true);
                $promoted = $this->promotedIndex($this->newAlias, $this->dest);
                $this->restoreMetadataBlocks($this->dest, $this->deferredBlocks, $promoted->raw);

                return;
            }

            if ($completed) {
                $this->finishUpdate(completed: true);

                return;
            }

            $tries++;

            if ($tries > $maxTries) {
                throw new RuntimeException('Index update is not completed. Tried '.$tries.' times.');
            }

            sleep(1);
        }
    }
}
