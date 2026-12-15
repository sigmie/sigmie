<?php

declare(strict_types=1);

namespace Sigmie\Index;

use Elastic\Transport\Exception\NoNodeAvailableException;
use Psr\Http\Client\NetworkExceptionInterface;
use RuntimeException;
use Sigmie\Base\APIs\Analyze;
use Sigmie\Base\APIs\Index as IndexAPI;
use Sigmie\Base\APIs\Reindex;
use Sigmie\Base\ElasticsearchException;
use Sigmie\Document\AliveCollection;
use Sigmie\Index\Actions as IndexActions;
use Sigmie\Index\Alias\Actions as AliasActions;
use Sigmie\Index\Alias\AliasAlreadyExists;
use Sigmie\Index\Contracts\Mappings as MappingsInterface;
use Sigmie\Index\Contracts\Settings as SettingsInterface;
use stdClass;
use Throwable;

use function Sigmie\Functions\response_value;

class AliasedIndex extends Index
{
    use AliasActions;
    use Analyze;
    use IndexActions;
    use IndexAPI;
    use Reindex;

    public function __construct(
        string $name,
        protected string $alias,
        ?SettingsInterface $settings = null,
        ?MappingsInterface $mappings = null,
        ?array $raw = null
    ) {
        parent::__construct($name, $settings, $mappings, $raw);
    }

    public static function fromRaw(string $name, array $raw): static
    {
        $aliases = $raw['aliases'] ?? [];
        $alias = is_array($aliases) ? array_key_first($aliases) : null;

        if (! is_string($alias) && ! is_int($alias)) {
            throw new RuntimeException('An aliased index payload needs an alias name.');
        }

        $settings = Settings::fromRaw($raw);
        $analysis = $settings->analysis();
        $mappings = Mappings::create($raw['mappings'], $analysis->analyzers(), $analysis->normalizers());

        // The class stores one alias. A payload with several keeps the first name.
        return new static($name, (string) $alias, $settings, $mappings, $raw);
    }

    public function collect(bool $refresh = false): AliveCollection
    {
        return new AliveCollection(
            $this->alias,
            $this->elasticsearchConnection,
            $refresh ? 'true' : 'false',
            requireAlias: true,
        );
    }

    public function analyze(string $text, string $analyzer = 'default'): array
    {
        $res = $this->analyzeAPICall($this->name, $text, $analyzer);

        return array_map(fn ($token) => $token['token'], $res->json('tokens'));
    }

    public function update(callable $newUpdate): AliasedIndex
    {
        $this->assertUpdateAliasName($this->alias);

        $update = new UpdateIndex($this->elasticsearchConnection);
        $update->alias($this->alias);
        $update = $newUpdate($update);

        $newAlias = $update->getAlias();
        $this->assertUpdateAliasName($newAlias);

        $blueprint = $update->make();
        $definitionId = $this->definitionId($blueprint);

        $next = $this->recoverUpdate($newAlias, $definitionId) ?? ['mode' => 'prepare', 'previous' => null];
        $recoveredLoss = false;

        while (true) {
            if ($next['mode'] === 'promote') {
                return $this->finishBlockingTask($next['task']);
            }

            if ($next['mode'] === 'poll') {
                $task = $next['task'];
            } else {
                $copy = $this->prepareBlockingCopy($update, $blueprint, $definitionId, $next['previous']);

                try {
                    $taskId = $this->reindexAPICall(
                        $this->name,
                        $copy['copy_alias'],
                        waitForCompletion: false,
                        pipeline: '_none',
                        batchSize: $copy['batch_size'],
                        requireAlias: true,
                    )->json('task');

                    if (! is_string($taskId) || $taskId === '') {
                        throw new RuntimeException('Reindex did not return a task ID.');
                    }
                } catch (Throwable $error) {
                    $classification = $this->classifySubmissionFailure($error);
                    if ($classification === 'rejected') {
                        $this->rollbackBlockingCopy($error, $copy);
                    }

                    if ($classification === 'ack_lost' && ! $recoveredLoss) {
                        $recoveredLoss = true;
                        $next = ['mode' => 'prepare', 'previous' => $this->blockingPrevious($copy, null)];

                        continue;
                    }

                    throw $error;
                }

                $task = [...$copy, 'task' => $taskId];

                try {
                    $this->recordBlockingTaskWithRetry($task, $definitionId, ready: false);
                } catch (Throwable $error) {
                    $this->rollbackBlockingCopy($error, $copy, $taskId);
                }
            }

            while (true) {
                try {
                    $progress = $this->observeBlockingTask($task);
                } catch (Throwable $error) {
                    if (! $recoveredLoss && $this->isTaskResultMissing($error)) {
                        $recoveredLoss = true;
                        $next = ['mode' => 'prepare', 'previous' => $this->blockingPrevious($task, $task['task'])];

                        continue 2;
                    }

                    throw $error;
                }

                if ($progress['state'] === 'running') {
                    continue;
                }

                if ($progress['state'] === 'failed') {
                    $this->rollbackBlockingCopy($progress['error'], $task, $task['task']);
                }

                $this->recordBlockingTaskWithRetry($task, $definitionId, ready: true);

                return $this->finishBlockingTask($task);
            }
        }
    }

    public function asyncUpdate(callable $newUpdate): IndexUpdateTask
    {
        [$update, $requestedReplicas, $requestedRefresh, $deferredBlocks, $sourceWasWriteBlocked, $batchSize] = $this->preparedUpdate($newUpdate);
        $index = $update->make();
        $this->claimUpdate($index);

        try {
            $finalPipeline = $this->suspendFinalPipeline($index->name);
            $this->blockWrites($this->updateSourceAlias($index->name));
            $this->refreshIndex($this->name);

            return new IndexUpdateTask(
                $this->elasticsearchConnection,
                $this->name,
                $index->name,
                $this->alias,
                $update->getAlias(),
                $requestedReplicas,
                $requestedRefresh,
                deferredBlocks: $deferredBlocks,
                sourceWasWriteBlocked: $sourceWasWriteBlocked,
                finalPipeline: $finalPipeline,
                ownsUpdateLock: true,
                batchSize: $batchSize,
            );
        } catch (Throwable $throwable) {
            $this->rollbackWriteBlock($throwable, $sourceWasWriteBlocked, $index->name);
        }
    }

    /**
     * @return array{mode: 'prepare'|'poll'|'promote', previous?: array<string, mixed>, task?: array<string, mixed>}|null
     */
    private function recoverUpdate(string $newAlias, string $definitionId): ?array
    {
        $current = $this->getIndex($this->alias);
        if ($current instanceof AliasedIndex) {
            $sourceRaw = $current->raw ?? [];
            $aliases = $sourceRaw['aliases'] ?? null;
            if (! is_array($aliases)) {
                throw new RuntimeException('Expected source index aliases.');
            }

            $hasBlockingOwner = false;
            foreach (array_keys($aliases) as $aliasName) {
                if (str_starts_with((string) $aliasName, '.sigmie-update-blocking-')) {
                    $hasBlockingOwner = true;
                    break;
                }
            }

            if ($hasBlockingOwner) {
                $destination = $this->getIndex($this->updateLock($current->name));
                if (! $destination instanceof Index) {
                    throw new RuntimeException('Source is owned by an update without a recoverable lock.');
                }

                $record = $this->readUpdateRecord($destination, $definitionId);
                if ($record !== null) {
                    $previous = $record;
                } else {
                    $prefix = NewIndex::physicalNamePrefix($newAlias).'_';
                    $suffix = str_starts_with($destination->name, $prefix)
                        ? substr($destination->name, strlen($prefix))
                        : '';
                    if (strlen($suffix) !== 20 || ! ctype_digit($suffix)) {
                        throw new RuntimeException('Unrecorded update belongs to a different alias.');
                    }

                    $previous = [
                        'source' => $current->name,
                        'dest' => $destination->name,
                        'old_alias' => $this->alias,
                        'new_alias' => $newAlias,
                        'requested_replicas' => null,
                        'requested_refresh' => null,
                        'deferred_blocks' => [],
                        'final_pipeline' => null,
                        'source_uuid' => $this->requireIndexUuid($sourceRaw),
                        'destination_uuid' => $this->requireIndexUuid($destination->raw ?? []),
                        'fence' => 'physical',
                        'copy_alias' => null,
                        'source_was_write_blocked' => $this->isWriteBlocked($sourceRaw),
                        'block_requested' => $this->isWriteBlocked($sourceRaw),
                        'task' => null,
                        'ready' => false,
                    ];
                }

                $owner = $this->blockingSourceAlias($previous['dest']);
                $handleUuid = response_value($this->raw ?? [], 'settings.index.uuid');
                $handleMatchesUuid = ! is_string($handleUuid) || $handleUuid === '' || $handleUuid === $previous['source_uuid'];

                if ($previous['source'] !== $current->name
                    || $previous['old_alias'] !== $this->alias
                    || $previous['new_alias'] !== $newAlias
                    || count($aliases) !== 2
                    || (($aliases[$owner]['is_hidden'] ?? false) !== true)
                    || response_value($sourceRaw, 'settings.index.uuid') !== $previous['source_uuid']
                    || $this->name !== $current->name
                    || ! $handleMatchesUuid) {
                    throw new RuntimeException('Source is owned by a different index update.');
                }

                $this->checkCopyTarget(
                    $destination,
                    $previous['source'],
                    $previous['dest'],
                    $previous['destination_uuid'],
                    $previous['copy_alias'],
                );

                if ($record !== null && $record['ready']) {
                    if (! $this->isWriteBlocked($sourceRaw)) {
                        throw new RuntimeException('Source lost its write block before cutover.');
                    }

                    return ['mode' => 'promote', 'task' => $record];
                }

                if ($record !== null && $record['task'] !== null && $record['copy_alias'] !== null && $this->isWriteBlocked($sourceRaw)) {
                    return ['mode' => 'poll', 'task' => $record];
                }

                return ['mode' => 'prepare', 'previous' => $previous];
            }
        }

        $destination = $newAlias === $this->alias ? $current : $this->getIndex($newAlias);
        if (! $destination instanceof AliasedIndex) {
            return null;
        }

        $raw = $destination->raw ?? [];
        $hasFinishMarker = array_key_exists($this->updateFinishAlias($destination->name), $raw['aliases'] ?? []);
        if (! $hasFinishMarker && ! $this->hasPendingMetadataRestore($destination->name, $raw)) {
            return null;
        }

        $record = $this->readUpdateRecord($destination, $definitionId);
        if ($record === null) {
            throw new RuntimeException('Live update has no recovery record.');
        }

        $handleUuid = response_value($this->raw ?? [], 'settings.index.uuid');
        if ($this->name === $record['dest']) {
            $matchesHandle = ! is_string($handleUuid) || $handleUuid === '' || $handleUuid === $this->requireIndexUuid($raw);
        } else {
            $matchesHandle = $record['old_alias'] === $this->alias
                && $this->name === $record['source']
                && (! is_string($handleUuid) || $handleUuid === '' || $handleUuid === $record['source_uuid']);
        }

        if (! $record['ready'] || $record['new_alias'] !== $newAlias || ! $matchesHandle) {
            throw new RuntimeException('Live generation is owned by a different index update.');
        }

        return ['mode' => 'promote', 'task' => $record];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readUpdateRecord(Index $destination, string $definitionId): ?array
    {
        $record = $destination->raw['mappings']['_meta'][NewIndex::UPDATE_RECORD] ?? null;
        if ($record === null) {
            return null;
        }

        if (! is_array($record)
            || ($record['definition'] ?? null) !== $definitionId
            || ($record['owns_update_lock'] ?? null) !== true) {
            throw new RuntimeException('Index update belongs to a different definition or owner.');
        }

        $task = $record['task'] ?? null;
        if ($task !== null && (! is_string($task) || $task === '')) {
            throw new RuntimeException('Invalid recorded reindex task ID.');
        }

        $source = $record['source'] ?? null;
        $dest = $record['dest'] ?? null;
        $oldAlias = $record['old_alias'] ?? null;
        $newAlias = $record['new_alias'] ?? null;
        if (! is_string($source) || ! is_string($dest) || ! is_string($oldAlias) || ! is_string($newAlias)) {
            throw new RuntimeException('Update record is missing an index or alias name.');
        }

        $this->assertLiteralName($source);
        $this->assertLiteralName($dest);
        $this->assertUpdateAliasName($oldAlias);
        $this->assertUpdateAliasName($newAlias);

        $sourceUuid = $record['source_uuid'] ?? null;
        if (! is_string($sourceUuid) || $sourceUuid === '') {
            throw new RuntimeException('Expected update source UUID.');
        }

        $fence = $this->parseUpdateFence($record['fenced'] ?? null);
        $fenced = $fence !== 'physical';
        $ready = $record['ready'] ?? null;
        if (! is_bool($ready)) {
            throw new RuntimeException('Expected update copy state.');
        }

        $destinationUuid = $this->requireIndexUuid($destination->raw ?? []);
        $recordedDestUuid = $record['destination_uuid'] ?? null;
        $initial = $fenced && $task === null && ! $ready && $recordedDestUuid === null;
        if ($dest !== $destination->name || (! $initial && $recordedDestUuid !== $destinationUuid)) {
            throw new RuntimeException('Update record refers to a different destination.');
        }

        if (($ready || ! $fenced) && $task === null) {
            throw new RuntimeException('Update record requires a reindex task ID.');
        }

        $sourceWasWriteBlocked = $record['source_was_write_blocked'] ?? null;
        if (! is_bool($sourceWasWriteBlocked)) {
            throw new RuntimeException('Expected original source write block state.');
        }

        $replicas = $record['requested_replicas'] ?? null;
        if ($replicas !== null && (! is_int($replicas) || $replicas < 0)) {
            throw new RuntimeException('Invalid update replica count.');
        }

        $refresh = $record['requested_refresh'] ?? null;
        if ($refresh !== null && ! is_string($refresh)) {
            throw new RuntimeException('Invalid packed update refresh interval.');
        }

        $deferredBlocks = $record['deferred_blocks'] ?? [];
        if (! is_array($deferredBlocks) || ! array_is_list($deferredBlocks)) {
            throw new RuntimeException('Invalid packed update deferred blocks.');
        }

        foreach ($deferredBlocks as $block) {
            if (! is_string($block) || ! in_array($block, NewIndex::ACCESS_BLOCKS, true)) {
                throw new RuntimeException('Invalid packed update deferred blocks.');
            }
        }

        $finalPipeline = $record['final_pipeline'] ?? null;
        if ($finalPipeline !== null && ! is_string($finalPipeline)) {
            throw new RuntimeException('Invalid packed update final pipeline.');
        }

        return [
            'source' => $source,
            'dest' => $dest,
            'old_alias' => $oldAlias,
            'new_alias' => $newAlias,
            'requested_replicas' => $replicas,
            'requested_refresh' => $refresh,
            'deferred_blocks' => $deferredBlocks,
            'final_pipeline' => $finalPipeline,
            'source_uuid' => $sourceUuid,
            'destination_uuid' => $destinationUuid,
            'fence' => $fence,
            'copy_alias' => $this->updateCopyAlias($dest, $destinationUuid, $fence),
            'source_was_write_blocked' => $sourceWasWriteBlocked,
            'block_requested' => true,
            'task' => $task,
            'ready' => $ready,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @return array<string, mixed>
     */
    private function prepareBlockingCopy(
        UpdateIndex $update,
        Index $blueprint,
        string $definitionId,
        ?array $previous,
    ): array {
        $newAlias = $update->getAlias();
        $previousOwner = $previous !== null ? $this->blockingSourceAlias($previous['dest']) : null;
        $sources = $this->checkRetirementSources([$this->name], $this->alias, copyDocuments: true, owner: $previousOwner);
        $raw = $sources[$this->name] ?? [];

        if ($this->hasPendingMetadataRestore($this->name, $raw)) {
            throw new RuntimeException('An earlier update is still restoring index settings.');
        }

        $previousUuid = response_value($this->raw ?? [], 'settings.index.uuid');
        if (is_string($previousUuid) && $previousUuid !== '' && response_value($raw, 'settings.index.uuid') !== $previousUuid) {
            throw new RuntimeException(sprintf("Source index '%s' was replaced.", $this->name));
        }

        $sourceUuid = $this->requireIndexUuid($raw);
        $sourceWasWriteBlocked = $previous !== null
            ? $previous['source_was_write_blocked']
            : $this->isWriteBlocked($raw);

        $batchSize = min(1000, (int) (response_value($raw, 'settings.index.max_result_window') ?? 1000));
        if ($batchSize <= 0) {
            throw new RuntimeException('Source max_result_window must be positive.');
        }

        if ($newAlias !== $this->alias && $this->indexExists($newAlias)) {
            throw AliasAlreadyExists::forAlias($newAlias);
        }

        if ($previous !== null) {
            $this->verifyCopyTarget(
                $this->name,
                $previous['dest'],
                $previous['destination_uuid'],
                $previous['copy_alias'],
            );
        }

        $requestedReplicas = $blueprint->settings->replicaShards();
        $refresh = $blueprint->settings->toRaw()['refresh_interval'] ?? null;
        $requestedRefresh = is_string($refresh) || is_int($refresh) ? (string) $refresh : null;

        $build = clone $update;
        if ($requestedRefresh === null) {
            $build->config('refresh_interval', '-1');
        }

        $build->useBulkReplicas();
        $deferredBlocks = $build->deferAccessBlocks();
        $destination = $build->make();
        $destName = $destination->name;

        $copy = [
            'source' => $this->name,
            'dest' => $destName,
            'old_alias' => $this->alias,
            'new_alias' => $newAlias,
            'requested_replicas' => $requestedReplicas,
            'requested_refresh' => $requestedRefresh,
            'deferred_blocks' => $deferredBlocks,
            'final_pipeline' => null,
            'source_uuid' => $sourceUuid,
            'destination_uuid' => '',
            'fence' => 'alias_only',
            'copy_alias' => null,
            'source_was_write_blocked' => $sourceWasWriteBlocked,
            'block_requested' => $previous !== null && $this->isWriteBlocked($raw),
            'batch_size' => $batchSize,
        ];

        $initialRecord = $this->buildRecoveryRecord($copy, $definitionId, task: null, ready: false);
        $driver = $this->elasticsearchConnection->driver();
        $mappingsRaw = $destination->mappings->toRaw($driver);
        $meta = (array) ($mappingsRaw['_meta'] ?? []);
        $meta[NewIndex::UPDATE_RECORD] = $initialRecord;
        $mappingsRaw['_meta'] = (object) $meta;

        $reservation = $this->updateReservationAlias($destName);
        $this->indexAPICall($destName, 'PUT', [
            'settings' => $destination->settings->toRaw(),
            'mappings' => $mappingsRaw,
            'aliases' => (object) [$reservation => ['is_hidden' => true]],
        ]);

        $destSettingsResp = $this->indexAPICall($destName.'/_settings', 'GET')->json();
        $destinationUuid = $this->requireIndexUuid($destSettingsResp[$destName] ?? []);
        $copyAlias = $this->updateCopyAlias($destName, $destinationUuid, 'alias_only');
        $copy['destination_uuid'] = $destinationUuid;
        $copy['copy_alias'] = $copyAlias;

        $owner = $this->blockingSourceAlias($destName);
        $lock = $this->updateLock($this->name);
        $actions = [];

        if ($previous !== null && $previousOwner !== null) {
            $actions[] = ['remove' => ['index' => $this->name, 'alias' => $previousOwner, 'must_exist' => true]];
            $actions[] = ['remove' => ['index' => $previous['dest'], 'alias' => $lock, 'must_exist' => true]];
            if ($previous['copy_alias'] !== null) {
                if ($previous['fence'] === 'alias_only') {
                    $actions[] = ['remove' => ['index' => $previous['dest'], 'alias' => $previous['copy_alias'], 'must_exist' => true]];
                    $actions[] = ['add' => ['index' => $previous['dest'], 'alias' => $this->updateAbandonedAlias($sourceUuid), 'is_hidden' => true]];
                } else {
                    // Dropping a legacy lowercase alias would let a later batch auto-create it.
                    $actions[] = ['add' => ['index' => $previous['dest'], 'alias' => $previous['copy_alias'], 'is_hidden' => true, 'is_write_index' => false]];
                }
            }
        }

        $actions[] = ['add' => ['index' => $this->name, 'alias' => $owner, 'is_hidden' => true]];
        $actions[] = ['add' => ['index' => $destName, 'alias' => $lock, 'is_hidden' => true, 'is_write_index' => true]];
        $actions[] = ['add' => ['index' => $destName, 'alias' => $copyAlias, 'is_hidden' => true, 'is_write_index' => true]];
        $actions[] = ['remove' => ['index' => $destName, 'alias' => $reservation, 'must_exist' => true]];

        try {
            $this->applyAliasActions($this->alias, $actions);
        } catch (Throwable $throwable) {
            $verified = false;
            if ($previous !== null) {
                try {
                    $this->verifyCopyTarget($this->name, $destName, $destinationUuid, $copyAlias);
                    $verified = true;
                } catch (Throwable) {
                    $verified = false;
                }
            }

            if (! $verified) {
                $this->rollbackBlockingCopy($throwable, $copy);
            }
        }

        $knownTask = $previous !== null && is_string($previous['task'] ?? null)
            ? [$previous['dest'], $previous['task']]
            : null;
        $this->cleanAbandoned($this->name, $sourceUuid, $knownTask);

        if ($previous !== null && is_string($previous['task'] ?? null) && $previous['fence'] !== 'alias_only') {
            $this->cancelStaleReindexTask(
                $previous['task'],
                $this->name,
                $previous['copy_alias'] ?? $previous['dest'],
            );
        }

        try {
            $current = $this->checkRetirementSources([$this->name], $this->alias, copyDocuments: false, owner: $owner);
            if (is_string($previousUuid) && $previousUuid !== '' && response_value($current[$this->name] ?? [], 'settings.index.uuid') !== $previousUuid) {
                throw new RuntimeException(sprintf("Source index '%s' was replaced.", $this->name));
            }

            $this->verifyCopyTarget($this->name, $destName, $destinationUuid, $copyAlias);

            $pipeline = response_value($destSettingsResp[$destName] ?? [], 'settings.index.final_pipeline');
            if (is_string($pipeline) && $pipeline !== '' && $pipeline !== '_none') {
                $this->indexAPICall($copyAlias.'/_settings', 'PUT', ['final_pipeline' => '_none']);
                $copy['final_pipeline'] = $pipeline;
            }
        } catch (Throwable $throwable) {
            $this->rollbackBlockingCopy($throwable, $copy);
        }

        $copy['block_requested'] = true;

        try {
            $this->blockWrites($owner);
            $this->refreshIndex($this->name);
        } catch (Throwable $throwable) {
            $this->rollbackBlockingCopy($throwable, $copy);
        }

        return $copy;
    }

    /**
     * @param  array<string, mixed>  $task
     * @return array{state: 'running'|'complete'|'failed', error?: Throwable}
     */
    private function observeBlockingTask(array $task): array
    {
        $expectedDest = $task['copy_alias'] ?? $task['dest'];

        try {
            $status = $this->indexAPICall('_tasks/'.$task['task'].'?wait_for_completion=true&timeout=1s', 'GET')->json();
        } catch (ElasticsearchException $elasticsearchException) {
            $payload = $elasticsearchException->json('completed') === true
                ? $elasticsearchException->toRaw()
                : ($elasticsearchException->json('json.completed') === true ? $elasticsearchException->json('json') : null);

            if (is_array($payload) && $this->matchesReindexTask($payload, $task['source'], $expectedDest)) {
                return ['state' => 'failed', 'error' => $elasticsearchException];
            }

            if ($elasticsearchException->json('type') === 'timeout_exception' || $elasticsearchException->getCode() === 408) {
                return ['state' => 'running'];
            }

            throw $elasticsearchException;
        }

        if (! is_array($status) || ! is_bool($status['completed'] ?? null)) {
            throw new RuntimeException('Reindex task status did not report whether it completed.');
        }

        if (! $status['completed']) {
            return ['state' => 'running'];
        }

        if (! $this->matchesReindexTask($status, $task['source'], $expectedDest)) {
            throw new RuntimeException('Completed reindex task does not match the packed physical indices.');
        }

        $response = $status['response'] ?? null;
        if ($task['copy_alias'] !== null
            && (! is_array($response) || ! is_array($response['failures'] ?? null) || ! is_bool($response['timed_out'] ?? null))) {
            throw new RuntimeException('Completed reindex task has no result.');
        }

        try {
            $this->assertReindexSucceeded($response);
        } catch (RuntimeException $runtimeException) {
            return ['state' => 'failed', 'error' => $runtimeException];
        }

        return ['state' => 'complete'];
    }

    /**
     * @param  array<string, mixed>  $task
     */
    private function recordBlockingTaskWithRetry(array $task, string $definitionId, bool $ready): void
    {
        try {
            $this->recordBlockingTask($task, $definitionId, $ready);
        } catch (Throwable $throwable) {
            if (! $this->isLostReply($throwable)) {
                throw $throwable;
            }

            $this->recordBlockingTask($task, $definitionId, $ready);
        }
    }

    /**
     * @param  array<string, mixed>  $task
     */
    private function recordBlockingTask(array $task, string $definitionId, bool $ready): void
    {
        if ($task['copy_alias'] === null) {
            return;
        }

        $destination = $this->verifyCopyTarget(
            $task['source'],
            $task['dest'],
            $task['destination_uuid'],
            $task['copy_alias'],
        );

        $current = $destination->raw['mappings']['_meta'][NewIndex::UPDATE_RECORD] ?? [];
        if (($current['task'] ?? null) === $task['task'] && (($current['ready'] ?? false) === true || ! $ready)) {
            return;
        }

        $record = $this->buildRecoveryRecord($task, $definitionId, $task['task'], $ready);
        $meta = (array) ($destination->raw['mappings']['_meta'] ?? []);
        $meta[NewIndex::UPDATE_RECORD] = $record;

        $response = $this->indexAPICall($task['copy_alias'].'/_mapping', 'PUT', ['_meta' => $meta]);
        if ($response->json('acknowledged') !== true) {
            throw new RuntimeException('Update recovery record was not acknowledged.');
        }
    }

    /**
     * @param  array<string, mixed>  $task
     */
    private function finishBlockingTask(array $task): AliasedIndex
    {
        $source = $task['source'];
        $dest = $task['dest'];
        $oldAlias = $task['old_alias'];
        $newAlias = $task['new_alias'];
        $sourceUuid = $task['source_uuid'];
        $destinationUuid = $task['destination_uuid'];
        $copyAlias = $task['copy_alias'];
        $owner = $this->blockingSourceAlias($dest);
        $lock = $this->updateLock($source);

        if ($this->aliasIndices($newAlias) !== [$dest]) {
            $this->verifyCopyTarget($source, $dest, $destinationUuid, $copyAlias);
            $settingsTarget = $copyAlias ?? $lock;
            $this->restoreReindexSettings(
                $settingsTarget,
                $task['requested_replicas'],
                $task['requested_refresh'],
                $task['deferred_blocks'],
                $task['final_pipeline'],
            );

            $sources = $this->checkRetirementSources([$source], $oldAlias, copyDocuments: false, owner: $owner);
            $sourceRaw = $sources[$source] ?? [];
            if (response_value($sourceRaw, 'settings.index.uuid') !== $sourceUuid || ! $this->isWriteBlocked($sourceRaw)) {
                throw new RuntimeException('Source changed or lost its write block before cutover.');
            }

            $this->verifyCopyTarget($source, $dest, $destinationUuid, $copyAlias);
            $this->moveAlias(
                $newAlias,
                [$source],
                $dest,
                $oldAlias,
                pendingAlias: $lock,
                markRetired: true,
                sourceMarker: $owner,
                copyAlias: $copyAlias,
                finishAlias: $this->updateFinishAlias($dest),
            );
        }

        return $this->finishBlockingRetirement($task);
    }

    /**
     * @param  array<string, mixed>  $task
     */
    private function finishBlockingRetirement(array $task): AliasedIndex
    {
        $source = $task['source'];
        $dest = $task['dest'];
        $newAlias = $task['new_alias'];
        $sourceUuid = $task['source_uuid'];
        $destinationUuid = $task['destination_uuid'];
        $deferredBlocks = $task['deferred_blocks'];

        $updated = $this->promotedBlockingDestination($newAlias, $dest, $destinationUuid);
        $finish = $this->updateFinishAlias($dest);
        $retired = $this->retiredAlias($dest);
        $retireAfterRestore = array_intersect(NewIndex::METADATA_BLOCKS, $deferredBlocks) !== [];

        $aliases = $updated->raw['aliases'] ?? [];
        $finishing = array_key_exists($finish, $aliases);
        if ($finishing) {
            if (($aliases[$finish]['is_hidden'] ?? false) !== true) {
                throw new RuntimeException('Update retirement marker is not hidden.');
            }

            $this->verifyIndexAliases($dest, $updated->raw ?? [], $newAlias, $finish);
            if (! $retireAfterRestore) {
                $this->removeOwnedIndex($source, $retired, $sourceUuid);
            }

            $this->applyAliasActions($newAlias, [
                ['remove' => ['index' => $dest, 'alias' => $finish, 'must_exist' => true]],
            ]);
            $updated = $this->promotedBlockingDestination($newAlias, $dest, $destinationUuid);
        }

        $this->verifyIndexAliases($dest, $updated->raw ?? [], $newAlias, null);

        if ($retireAfterRestore) {
            // Metadata blocks prevent alias edits. Keep the retired source as the
            // recovery marker after removing the finish alias.
            $pending = $this->ownsIndex($source, $retired, $sourceUuid);
            if ($finishing || $pending) {
                $this->restoreMetadataBlocks($dest, $deferredBlocks, $updated->raw);
            }

            if ($pending) {
                $this->removeOwnedIndex($source, $retired, $sourceUuid);
            }
        }

        return $updated;
    }

    private function promotedBlockingDestination(string $alias, string $destination, string $destinationUuid): AliasedIndex
    {
        $index = $this->promotedIndex($alias, $destination);
        if ($this->requireIndexUuid($index->raw ?? []) !== $destinationUuid) {
            throw new RuntimeException('Promoted update destination was replaced.');
        }

        return $index;
    }

    /**
     * @param  array<string, mixed>  $copy
     */
    private function rollbackBlockingCopy(Throwable $cause, array $copy, ?string $knownTask = null): never
    {
        $unblock = ($copy['block_requested'] ?? false) && ! ($copy['source_was_write_blocked'] ?? false);

        try {
            $this->releaseBlockingUpdate(
                $copy['source'],
                $copy['old_alias'],
                $copy['dest'],
                $copy['source_uuid'],
                $copy['destination_uuid'],
                $copy['copy_alias'],
                $unblock,
                $knownTask,
            );
        } catch (Throwable $throwable) {
            throw new RuntimeException(
                sprintf("Could not restore writes to '%s' after the update failed. ", $this->name).$throwable->getMessage(),
                $throwable->getCode(),
                previous: $cause,
            );
        }

        throw $cause;
    }

    /**
     * @param  array<string, mixed>  $copy
     * @return array<string, mixed>
     */
    private function blockingPrevious(array $copy, ?string $task): array
    {
        return [
            'source' => $copy['source'],
            'dest' => $copy['dest'],
            'old_alias' => $copy['old_alias'],
            'new_alias' => $copy['new_alias'],
            'source_uuid' => $copy['source_uuid'],
            'destination_uuid' => $copy['destination_uuid'],
            'fence' => $copy['fence'],
            'copy_alias' => $copy['copy_alias'],
            'source_was_write_blocked' => $copy['source_was_write_blocked'],
            'task' => $task,
        ];
    }

    /**
     * @param  array<string, mixed>  $copy
     * @return array<string, mixed>
     */
    private function buildRecoveryRecord(array $copy, string $definitionId, ?string $task, bool $ready): array
    {
        $record = [
            'source' => $copy['source'],
            'dest' => $copy['dest'],
            'old_alias' => $copy['old_alias'],
            'new_alias' => $copy['new_alias'],
            'requested_replicas' => $copy['requested_replicas'],
            'requested_refresh' => $copy['requested_refresh'],
            'deferred_blocks' => $copy['deferred_blocks'],
            'final_pipeline' => $copy['final_pipeline'],
            'source_was_write_blocked' => $copy['source_was_write_blocked'],
            'owns_update_lock' => true,
            'definition' => $definitionId,
            'source_uuid' => $copy['source_uuid'],
            'fenced' => match ($copy['fence']) {
                'physical' => false,
                'legacy_alias' => true,
                default => 'alias_only',
            },
            'ready' => $ready,
        ];

        if ($task !== null) {
            $record['task'] = $task;
            $record['destination_uuid'] = $copy['destination_uuid'];
        }

        return $record;
    }

    private function definitionId(Index $blueprint): string
    {
        $driver = $this->elasticsearchConnection->driver();
        $mappings = $blueprint->mappings->toRaw($driver);
        if (isset($mappings['_meta'])) {
            $meta = (array) $mappings['_meta'];
            unset($meta[NewIndex::UPDATE_RECORD]);
            $mappings['_meta'] = (object) $meta;
        }

        $encoded = json_encode(
            $this->canonicalizeDefinition([
                'settings' => $blueprint->settings->toRaw(),
                'mappings' => $mappings,
            ]),
            JSON_THROW_ON_ERROR,
        );

        return 'definition-'.hash('sha256', $encoded);
    }

    private function canonicalizeDefinition(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $array = (array) $value;
            ksort($array, SORT_STRING);

            return (object) array_map($this->canonicalizeDefinition(...), $array);
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map($this->canonicalizeDefinition(...), $value);
            }

            ksort($value, SORT_STRING);

            return array_map($this->canonicalizeDefinition(...), $value);
        }

        return $value;
    }

    /**
     * @return 'rejected'|'ack_lost'|'unconfirmed'
     */
    private function classifySubmissionFailure(Throwable $error): string
    {
        if ($error instanceof RuntimeException && $error->getMessage() === 'Reindex did not return a task ID.') {
            return 'ack_lost';
        }

        if ($error instanceof NetworkExceptionInterface || $error->getPrevious() instanceof NetworkExceptionInterface) {
            return 'ack_lost';
        }

        if ($error instanceof NoNodeAvailableException) {
            return 'rejected';
        }

        if (! $error instanceof ElasticsearchException) {
            return 'rejected';
        }

        $status = $error->getCode();
        $type = $error->json('type');
        $malformed = in_array($type, ['invalid_json_response', 'invalid_gzip_response'], true);
        $structured = is_string($type)
            && $type !== ''
            && ! str_starts_with($type, 'Request failed with code ')
            && ! $malformed;

        if ($structured || in_array($status, [401, 403, 405, 409, 413, 415, 422, 429], true)) {
            return 'rejected';
        }

        if (in_array($status, [408, 502, 504], true) || ($malformed && $status >= 200 && $status < 300)) {
            return 'ack_lost';
        }

        return 'unconfirmed';
    }

    private function isLostReply(Throwable $error): bool
    {
        if ($error instanceof NetworkExceptionInterface || $error->getPrevious() instanceof NetworkExceptionInterface) {
            return true;
        }

        if ($error instanceof ElasticsearchException) {
            if ($error->json('acknowledged') === false) {
                return true;
            }

            if (in_array($error->json('type'), ['invalid_json_response', 'invalid_gzip_response'], true)) {
                return true;
            }

            return in_array($error->getCode(), [408, 502, 503, 504], true);
        }

        return false;
    }

    private function isTaskResultMissing(Throwable $error): bool
    {
        if ($error instanceof RuntimeException
            && in_array($error->getMessage(), [
                'Completed reindex task has no result.',
                'Reindex task status did not report whether it completed.',
            ], true)) {
            return true;
        }

        if ($error instanceof ElasticsearchException) {
            $status = $error->getCode();
            $type = $error->json('type');
            if ($status === 404 && in_array($type, [null, '', 'resource_not_found_exception', 'task_not_found_exception'], true)) {
                return true;
            }

            if ($status >= 200 && $status < 300 && $this->isLostReply($error)) {
                return true;
            }
        }

        return false;
    }

    private function claimUpdate(Index $destination): void
    {
        $this->createIndex($destination->name, $destination->settings, $destination->mappings);

        $owner = $this->updateSourceAlias($destination->name);

        try {
            // Elasticsearch permits one write index per alias. Acquire the lock
            // and its attempt-specific rollback target in one cluster-state update.
            $this->applyAliasActions($this->alias, [
                ['add' => ['index' => $this->name, 'alias' => $owner, 'is_hidden' => true]],
                ['add' => ['index' => $destination->name, 'alias' => $this->updateLock($this->name), 'is_hidden' => true, 'is_write_index' => true]],
            ]);
        } catch (Throwable $throwable) {
            try {
                if (array_key_exists($this->name, $this->aliasSources($owner))) {
                    $this->releaseUpdate($this->name, $destination->name, sourceWasWriteBlocked: true);
                }

                $this->ensureIndexDeleted($destination->name);
            } catch (Throwable $cleanupError) {
                throw new RuntimeException(
                    sprintf("Could not clean up unclaimed destination '%s' after update claim failed. ", $destination->name).$cleanupError->getMessage(),
                    $throwable->getCode(),
                    previous: $throwable,
                );
            }

            throw $throwable;
        }
    }

    private function rollbackWriteBlock(Throwable $cause, bool $sourceWasWriteBlocked, string $destination): never
    {
        try {
            $this->releaseUpdate($this->name, $destination, $sourceWasWriteBlocked);
        } catch (Throwable $throwable) {
            throw new RuntimeException(sprintf("Could not restore writes to '%s' after the update failed. ", $this->name).$throwable->getMessage(), $throwable->getCode(), previous: $cause);
        }

        throw $cause;
    }

    /**
     * The callback runs before the temporary refresh of -1. That -1 is only
     * the build setting, so it is written when the callback omitted
     * refresh_interval. A value the callback set, including -1, stays on the
     * created index and is restored after reindex. An omitted value becomes
     * 1s, or 5s when the connection is serverless.
     *
     * @return array{0: UpdateIndex, 1: ?int, 2: ?string, 3: list<string>, 4: bool, 5: int}
     */
    private function preparedUpdate(callable $newUpdate): array
    {
        $this->assertUpdateAliasName($this->alias);

        $sources = $this->checkRetirementSources([$this->name], $this->alias, copyDocuments: true);
        $raw = $sources[$this->name] ?? [];
        if ($this->hasPendingMetadataRestore($this->name, $raw)) {
            throw new RuntimeException('An earlier update is still restoring index settings.');
        }

        $previousUuid = response_value($this->raw ?? [], 'settings.index.uuid');
        if (is_string($previousUuid) && $previousUuid !== '' && response_value($raw, 'settings.index.uuid') !== $previousUuid) {
            throw new RuntimeException(sprintf("Source index '%s' was replaced.", $this->name));
        }

        $sourceWasWriteBlocked = $this->isWriteBlocked($raw);
        // A scroll batch larger than the source's max_result_window is rejected.
        $batchSize = min(1000, (int) (response_value($raw, 'settings.index.max_result_window') ?? 1000));
        if ($batchSize <= 0) {
            throw new RuntimeException('Source max_result_window must be positive.');
        }

        $update = new UpdateIndex($this->elasticsearchConnection);
        $update->alias($this->alias);
        $update = $newUpdate($update);

        $newAlias = $update->getAlias();
        $this->assertUpdateAliasName($newAlias);
        if ($newAlias !== $this->alias && $this->indexExists($newAlias)) {
            throw AliasAlreadyExists::forAlias($newAlias);
        }

        $blueprint = $update->make();
        $requestedReplicas = $blueprint->settings->replicaShards();
        $refresh = $blueprint->settings->toRaw()['refresh_interval'] ?? null;
        $requestedRefresh = is_string($refresh) || is_int($refresh) ? (string) $refresh : null;

        // The callback can retain its builder. Apply temporary settings to our copy.
        $build = clone $update;
        if ($requestedRefresh === null) {
            $build->config('refresh_interval', '-1');
        }

        $build->useBulkReplicas();

        return [$build, $requestedReplicas, $requestedRefresh, $build->deferAccessBlocks(), $sourceWasWriteBlocked, $batchSize];
    }

    private function suspendFinalPipeline(string $destination): ?string
    {
        // Also read inherited templates. A reindex request only skips the default pipeline.
        $path = $destination.'/_settings';
        $settings = $this->indexAPICall($path.'?filter_path=*.settings.index.final_pipeline', 'GET')->json();
        $pipeline = $settings[$destination]['settings']['index']['final_pipeline'] ?? null;
        if ($pipeline === null || $pipeline === '_none') {
            return null;
        }

        $this->indexAPICall($path, 'PUT', ['final_pipeline' => '_none']);

        return $pipeline;
    }

    public function disableWrite(): void
    {
        $this->blockWrites($this->name);
    }

    private function blockWrites(string $target): void
    {
        $response = $this->indexAPICall($target.'/_block/write', 'PUT');

        $alreadyBlocked = $response->json('acknowledged') === true && $response->json('indices') === [];
        if ($response->json('shards_acknowledged') !== true && ! $alreadyBlocked) {
            throw new RuntimeException(sprintf("Write block for '%s' was not acknowledged by all shards.", $this->name));
        }
    }

    public function enableWrite(): void
    {
        $this->indexAPICall($this->name.'/_settings', 'PUT', [
            'index' => ['blocks.write' => false],
        ]);
    }

    public function delete(): bool
    {
        $current = $this->promotedIndex($this->alias, $this->name);
        $previousUuid = response_value($this->raw ?? [], 'settings.index.uuid');
        if (is_string($previousUuid) && $previousUuid !== '' && response_value($current->raw ?? [], 'settings.index.uuid') !== $previousUuid) {
            throw new RuntimeException(sprintf("Index '%s' was replaced.", $this->name));
        }

        $this->verifyIndexAliases($this->name, $current->raw ?? [], $this->alias);

        return $this->deleteIndex($this->name);
    }

    public function get(?string $path = null): mixed
    {
        return $path === null ? ($this->raw ?? []) : response_value($this->raw ?? [], $path);
    }
}
