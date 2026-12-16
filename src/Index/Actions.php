<?php

declare(strict_types=1);

namespace Sigmie\Index;

use RuntimeException;
use Sigmie\Base\APIs\Cat as CatAPI;
use Sigmie\Base\APIs\Index as IndexAPI;
use Sigmie\Base\APIs\Template;
use Sigmie\Base\ElasticsearchException;
use Sigmie\Enums\SearchEngineType;
use Sigmie\Index\Alias\Actions as AliasActions;
use Sigmie\Index\Alias\MultipleIndicesForAlias;
use Sigmie\Index\Contracts\Mappings as MappingsInterface;
use Sigmie\Index\Contracts\Settings as SettingsInterface;
use Sigmie\Index\Index as BaseIndex;
use Throwable;

use function Sigmie\Functions\response_value;

trait Actions
{
    use AliasActions;
    use CatAPI;
    use IndexAPI;
    use Template;

    protected function saveIndexTemplate(
        string $name,
        array $patterns,
        SettingsInterface $settings,
        MappingsInterface $mappings
    ): IndexTemplate {
        $driver = $this->elasticsearchConnection->driver();
        $patterns = array_values($patterns);

        $body = [
            'index_patterns' => $patterns,
            'settings' => $settings->toRaw(),
            'mappings' => $mappings->toRaw($driver),
        ];

        $response = $this->templateAPICall($name, 'PUT', $body);

        if ($response->json('acknowledged') !== true) {
            throw new RuntimeException(sprintf("Index template '%s' was not acknowledged.", $name));
        }

        return new IndexTemplate($name, $patterns, $settings, $mappings);
    }

    protected function createIndex(string $indexName, SettingsInterface $settings, MappingsInterface $mappings, array $aliases = []): void
    {
        $driver = $this->elasticsearchConnection->driver();

        $body = [
            'settings' => $settings->toRaw(),
            'mappings' => $mappings->toRaw($driver),
        ];

        if ($aliases !== []) {
            $body['aliases'] = (object) $aliases;
        }

        $this->indexAPICall($indexName, 'PUT', $body);
    }

    protected function indexExists(string $index): bool
    {
        $res = $this->indexAPICall($index, 'HEAD');

        return $res->code() === 200;
    }

    protected function getIndex(string $alias): BaseIndex|AliasedIndex|null
    {
        try {
            $res = $this->indexAPICall($alias, 'GET');
        } catch (ElasticsearchException $elasticsearchException) {
            $type = $elasticsearchException->json('type');

            if ($type === 'index_not_found_exception') {
                return null;
            }

            // @codeCoverageIgnoreStart
            throw $elasticsearchException;
            // @codeCoverageIgnoreEnd
        }

        $json = $res->json();

        if ($json === []) {
            return null;
        }

        if (count($json) > 1) {
            throw MultipleIndicesForAlias::forAlias($alias);
        }

        // The response key is the physical name, including resolved date math.
        $name = (string) array_key_first($json);
        $data = $json[$name];

        $settings = Settings::fromRaw($data['settings']);
        $analysis = $settings->analysis();
        $mappings = Mappings::create($data['mappings'], $analysis->analyzers(), $analysis->normalizers());

        if (isset($data['aliases']) && array_key_exists($alias, $data['aliases'])) {
            $index = new AliasedIndex($name, $alias, $settings, $mappings, $data);
            $index->setElasticsearchConnection($this->getElasticsearchConnection());

            return $index;
        }

        return new BaseIndex($name, $settings, $mappings, $data);
    }

    protected function promotedIndex(string $alias, string $destination): AliasedIndex
    {
        $index = $this->getIndex($alias);
        if (! $index instanceof AliasedIndex || $index->name !== $destination) {
            throw RebuildLost::forAlias($alias, $destination);
        }

        return $index;
    }

    protected function listIndices(string $pattern = '*'): array
    {
        $columns = 'index,health,status,uuid,pri,rep,docs.count,docs.deleted,store.size,pri.store.size,creation.date.string';
        if ($this->elasticsearchConnection->driver()->engine() === SearchEngineType::OpenSearch) {
            $catResponse = $this->catAPICall(sprintf('indices/%s?h=%s', $pattern, $columns), 'GET');
        } else {
            try {
                $catResponse = $this->catAPICall(sprintf('indices/%s?h=%s,dataset.size', $pattern, $columns), 'GET');
            } catch (ElasticsearchException $elasticsearchException) {
                if ($elasticsearchException->getCode() !== 400 || $elasticsearchException->json('type') !== 'illegal_argument_exception') {
                    throw $elasticsearchException;
                }

                $catResponse = $this->catAPICall(sprintf('indices/%s?h=%s', $pattern, $columns), 'GET');
            }
        }

        $aliasesResponse = $this->catAPICall('aliases', 'GET');

        $aliasesData = $aliasesResponse->json();

        $aliasesByIndex = [];
        foreach ($aliasesData as $aliasInfo) {
            $indexName = $aliasInfo['index'];
            $aliasName = $aliasInfo['alias'];

            if (! isset($aliasesByIndex[$indexName])) {
                $aliasesByIndex[$indexName] = [];
            }

            $aliasesByIndex[$indexName][] = $aliasName;
        }

        return array_map(function (array $values) use ($aliasesByIndex): ListedIndex {
            $aliases = $aliasesByIndex[$values['index']] ?? [];

            return ListedIndex::fromRaw($values, $aliases);
        }, $catResponse->json());
    }

    protected function deleteIndex(string $name): bool
    {
        $response = $this->indexAPICall($name, 'DELETE');

        return $response->json('acknowledged');
    }

    protected function ensureIndexDeleted(string $name): void
    {
        try {
            if (! $this->deleteIndex($name)) {
                throw new RuntimeException(sprintf("Deletion of '%s' was not acknowledged.", $name));
            }
        } catch (ElasticsearchException $elasticsearchException) {
            if ($elasticsearchException->json('type') !== 'index_not_found_exception') {
                throw $elasticsearchException;
            }
        }
    }

    protected function ownsIndex(string $name, string $marker, ?string $uuid = null): bool
    {
        try {
            $response = $this->indexAPICall($name.'?ignore_unavailable=true', 'GET');
        } catch (ElasticsearchException $elasticsearchException) {
            if ($elasticsearchException->json('type') === 'index_not_found_exception') {
                return false;
            }

            throw $elasticsearchException;
        }

        if ($response->code() !== 200) {
            throw new RuntimeException(sprintf("Could not confirm retirement of '%s'.", $name));
        }

        $json = $response->json();
        if (! is_array($json) || ! array_key_exists($name, $json)) {
            return false;
        }

        $raw = $json[$name];
        if (! is_array($raw) || ! isset($raw['aliases']) || ! is_array($raw['aliases'])) {
            throw new RuntimeException(sprintf("Could not confirm retirement of '%s'.", $name));
        }

        $aliases = $raw['aliases'];
        if (! array_key_exists($marker, $aliases)) {
            return false;
        }

        if ($uuid !== null) {
            $actualUuid = response_value($raw, 'settings.index.uuid');
            $hidden = ($aliases[$marker]['is_hidden'] ?? false) === true;
            if ($actualUuid !== $uuid || ! $hidden) {
                return false;
            }
        }

        if (count($aliases) !== 1) {
            throw new RuntimeException(sprintf("Index '%s' gained another alias before cleanup.", $name));
        }

        return true;
    }

    protected function removeOwnedIndex(string $name, string $marker, ?string $uuid = null): void
    {
        if ($this->ownsIndex($name, $marker, $uuid)) {
            $this->ensureIndexDeleted($name);
        }
    }

    protected function deleteRetiredIndices(array $indices, string $destination, bool $retry, ?string $sourceUuid = null): void
    {
        $marker = $this->retiredAlias($destination);
        foreach ($indices as $index) {
            if ($index === $destination) {
                continue;
            }

            $this->removeOwnedIndex($index, $marker, $sourceUuid);
        }
    }

    protected function verifyIndexAliases(string $name, array $raw, string $alias, ?string $owner = null): void
    {
        $aliases = $raw['aliases'] ?? null;
        if (! is_array($aliases)) {
            throw new RuntimeException(sprintf("Expected aliases for index '%s'.", $name));
        }

        if (! array_key_exists($alias, $aliases) || ($owner !== null && ! array_key_exists($owner, $aliases))) {
            throw new RuntimeException(sprintf("Index '%s' lost its lifecycle alias.", $name));
        }

        foreach (array_keys($aliases) as $other) {
            $otherName = (string) $other;
            if ($otherName !== $alias && $otherName !== $owner) {
                throw new RuntimeException(sprintf("Index '%s' also serves alias '%s'.", $name, $otherName));
            }
        }
    }

    protected function assertLiteralName(string $name): void
    {
        if ($name === ''
            || strlen($name) > 255
            || $name === '.'
            || $name === '..'
            || in_array($name[0], ['-', '+', '_'], true)
            || preg_match('/[\s\p{C}*?,#:\/\\\\<>|"]/u', $name) === 1
        ) {
            throw new RuntimeException('Expected a literal index or alias name.');
        }
    }

    protected function assertUpdateAliasName(string $alias): void
    {
        $this->assertLiteralName($alias);
        foreach (['.sigmie-update-', '.sigmie-rebuild-', '.sigmie-retired-'] as $prefix) {
            if (str_starts_with($alias, $prefix)) {
                throw new RuntimeException('Update uses a reserved lifecycle alias.');
            }
        }
    }

    protected function isWriteBlocked(array $raw): bool
    {
        return in_array(response_value($raw, 'settings.index.blocks.write'), [true, 'true'], true);
    }

    protected function requireIndexUuid(array $raw): string
    {
        $uuid = response_value($raw, 'settings.index.uuid');
        if (! is_string($uuid) || $uuid === '') {
            throw new RuntimeException('Expected index UUID.');
        }

        return $uuid;
    }

    protected function checkRetirementSources(array $indices, string $alias, bool $copyDocuments = false, ?string $owner = null): array
    {
        if ($indices === []) {
            return [];
        }

        $path = implode(',', $indices).'?filter_path=*.aliases,*.mappings._source,*.mappings._meta,*.settings.index.uuid,*.settings.index.blocks.write,*.settings.index.max_result_window';
        $sources = $this->indexAPICall($path, 'GET')->json();
        foreach ($indices as $index) {
            $aliases = $sources[$index]['aliases'] ?? [];
            if ($owner !== null && ! array_key_exists($owner, $aliases)) {
                throw new RuntimeException(sprintf("Source index '%s' lost its lifecycle alias.", $index));
            }

            unset($aliases[$alias]);
            if ($owner !== null) {
                unset($aliases[$owner]);
            }

            if ($aliases !== []) {
                throw new RuntimeException(sprintf("Index '%s' also serves alias '", $index).array_key_first($aliases)."'.");
            }

            if (! $copyDocuments) {
                continue;
            }

            $source = $sources[$index]['mappings']['_source'] ?? [];
            $included = (array) ($source['includes'] ?? []);
            $includesAll = $included === [] || in_array('*', $included, true);
            if (($source['enabled'] ?? true) === false || ! $includesAll || ($source['excludes'] ?? []) !== []) {
                throw new RuntimeException(sprintf("Cannot copy every indexed field from '%s' because _source is disabled or filtered. Rebuild '%s' from its original documents.", $index, $alias));
            }
        }

        return $sources;
    }

    protected function updateLock(string $source): string
    {
        return '.sigmie-update-lock-'.hash('sha256', $source);
    }

    protected function updateSourceAlias(string $destination): string
    {
        return '.sigmie-update-source-'.hash('sha256', $destination);
    }

    protected function blockingSourceAlias(string $destination): string
    {
        return '.sigmie-update-blocking-'.hash('sha256', $destination);
    }

    protected function updateFinishAlias(string $destination): string
    {
        return '.sigmie-update-finish-'.hash('sha256', $destination);
    }

    protected function updateAbandonedAlias(string $sourceUuid): string
    {
        return '.sigmie-update-abandoned-'.hash('sha256', $sourceUuid);
    }

    protected function updateReservationAlias(string $destination): string
    {
        return '.sigmie-update-unclaimed-'.hash('sha256', $destination);
    }

    protected function updateCopyAlias(string $destination, string $destinationUuid, string $fence = 'alias_only'): ?string
    {
        $prefix = match ($fence) {
            'physical' => null,
            'legacy_alias' => '.sigmie-update-copy',
            // Both engines accept uppercase in aliases and require lowercase index names.
            'alias_only' => '.sigmie-update-copy-A',
            default => throw new RuntimeException('Invalid update destination fence.'),
        };

        return $prefix === null ? null : $prefix.'-'.hash('sha256', $destination."\0".$destinationUuid);
    }

    protected function externalOwnerAlias(string $task, string $destination): string
    {
        return '.sigmie-update-external-'.hash('sha256', $task."\0".$destination);
    }

    protected function matchesReindexTask(array $status, string $source, string $destination): bool
    {
        $task = $status['task'] ?? null;
        if (! is_array($task) || ($task['action'] ?? null) !== 'indices:data/write/reindex') {
            return false;
        }

        $description = $task['description'] ?? null;
        if (! is_string($description)) {
            return false;
        }

        $expected = sprintf('reindex from [%s] to [%s]', $source, $destination);

        // Elasticsearch 7 appends its default document type to the destination.
        return $description === $expected || $description === $expected.'[_doc]';
    }

    protected function cancelStaleReindexTask(string $task, string $source, string $destination): void
    {
        if ($task === '' || preg_match('/[\s\p{C}\/\\\\?#]/u', $task) === 1) {
            return;
        }

        try {
            $status = $this->indexAPICall('_tasks/'.$task, 'GET')->json();
            if (($status['completed'] ?? null) === false
                && ($status['task']['cancellable'] ?? true) !== false
                && ($status['task']['cancelled'] ?? false) !== true
                && $this->matchesReindexTask($status, $source, $destination)) {
                $this->indexAPICall('_tasks/'.$task.'/_cancel', 'POST');
            }
        } catch (Throwable) {
            // Cancellation is best-effort cleanup after revoking the copy alias.
        }
    }

    protected function checkCopyTarget(
        BaseIndex $target,
        string $source,
        string $destination,
        string $destinationUuid,
        ?string $copyAlias,
    ): void {
        if ($target->name !== $destination) {
            throw new RuntimeException('Update lost its destination lock.');
        }

        if ($this->requireIndexUuid($target->raw ?? []) !== $destinationUuid) {
            throw new RuntimeException('Update destination was replaced.');
        }

        $aliases = $target->raw['aliases'] ?? null;
        if (! is_array($aliases)) {
            throw new RuntimeException('Expected update destination aliases.');
        }

        $isWriteAlias = static fn (string $alias): bool => isset($aliases[$alias])
            && is_array($aliases[$alias])
            && ($aliases[$alias]['is_write_index'] ?? false) === true
            && ($aliases[$alias]['is_hidden'] ?? false) === true;

        $expectedCount = 1 + ($copyAlias !== null ? 1 : 0);
        if (count($aliases) !== $expectedCount
            || ! $isWriteAlias($this->updateLock($source))
            || ($copyAlias !== null && ! $isWriteAlias($copyAlias))) {
            throw new RuntimeException('Update destination has different alias ownership.');
        }
    }

    protected function verifyCopyTarget(
        string $source,
        string $destination,
        string $destinationUuid,
        ?string $copyAlias,
    ): BaseIndex {
        $target = $this->getIndex($this->updateLock($source));
        if ($target === null) {
            throw new RuntimeException('Update lost its destination lock.');
        }

        $this->checkCopyTarget($target, $source, $destination, $destinationUuid, $copyAlias);

        return $target;
    }

    protected function parseUpdateFence(mixed $value): string
    {
        return match ($value) {
            null, false => 'physical',
            true => 'legacy_alias',
            'alias_only' => 'alias_only',
            default => throw new RuntimeException('Invalid update destination fence.'),
        };
    }

    /**
     * @param  array{0: string, 1: string}|null  $knownTask  [destinationName, taskId]
     */
    protected function cleanAbandoned(string $source, string $sourceUuid, ?array $knownTask = null): void
    {
        $abandoned = $this->updateAbandonedAlias($sourceUuid);
        try {
            $indices = $this->indexAPICall($abandoned.'?ignore_unavailable=true', 'GET')->json();
        } catch (ElasticsearchException $elasticsearchException) {
            if ($elasticsearchException->json('type') === 'index_not_found_exception') {
                return;
            }

            throw $elasticsearchException;
        }

        if (! is_array($indices) || $indices === []) {
            return;
        }

        foreach ($indices as $name => $raw) {
            $name = (string) $name;
            $this->assertLiteralName($name);
            if (! is_array($raw)) {
                throw new RuntimeException('Expected a physical index metadata object.');
            }

            $record = $raw['mappings']['_meta'][NewIndex::UPDATE_RECORD] ?? null;
            if (! is_array($record)) {
                throw new RuntimeException('Abandoned update destination changed before cleanup.');
            }

            $uuid = $this->requireIndexUuid($raw);
            $aliases = $raw['aliases'] ?? null;
            $fence = $this->parseUpdateFence($record['fenced'] ?? null);
            $recordedDestUuid = $record['destination_uuid'] ?? null;

            if ($fence === 'physical'
                || ($record['dest'] ?? null) !== $name
                || ($record['source'] ?? null) !== $source
                || ($record['source_uuid'] ?? null) !== $sourceUuid
                || ($recordedDestUuid !== null && $recordedDestUuid !== $uuid)
                || ! is_array($aliases)
                || count($aliases) !== 1
                || (($aliases[$abandoned]['is_hidden'] ?? false) !== true)) {
                throw new RuntimeException('Abandoned update destination changed before cleanup.');
            }

            // The atomic transfer revoked its write alias. Even a late copy cannot recreate it.
            $task = ($knownTask !== null && $knownTask[0] === $name)
                ? $knownTask[1]
                : (is_string($record['task'] ?? null) ? $record['task'] : null);

            $copyAlias = $this->updateCopyAlias($name, $uuid, $fence);
            if ($task !== null && $copyAlias !== null) {
                $this->cancelStaleReindexTask($task, $source, $copyAlias);
                $this->removeOwnedIndex($name, $abandoned, $uuid);
            } else {
                $this->ensureIndexDeleted($name);
            }
        }
    }

    protected function discardUnclaimed(string $source, string $sourceUuid, string $destination, string $destinationUuid): void
    {
        $reservation = $this->updateReservationAlias($destination);
        if (! $this->ownsIndex($destination, $reservation, $destinationUuid)) {
            return;
        }

        // The claim consumes this same reservation. A delayed claim cannot commit
        // after we revoke it, even if its first response was lost.
        $this->applyAliasActions($reservation, [
            ['remove' => ['index' => $destination, 'alias' => $reservation, 'must_exist' => true]],
            ['add' => ['index' => $destination, 'alias' => $this->updateAbandonedAlias($sourceUuid), 'is_hidden' => true]],
        ]);
        $this->cleanAbandoned($source, $sourceUuid);
    }

    protected function hasPendingMetadataRestore(string $name, array $raw): bool
    {
        $record = $raw['mappings']['_meta'][NewIndex::UPDATE_RECORD] ?? null;
        if (! is_array($record)
            || ($record['ready'] ?? null) !== true
            || ($record['dest'] ?? null) !== $name) {
            return false;
        }

        $deferredBlocks = $record['deferred_blocks'] ?? null;
        if (! is_array($deferredBlocks) || array_intersect(NewIndex::METADATA_BLOCKS, $deferredBlocks) === []) {
            return false;
        }

        $source = $record['source'] ?? null;
        if (! is_string($source)) {
            throw new RuntimeException('Expected retired source index.');
        }

        $this->assertLiteralName($source);

        $uuid = $record['source_uuid'] ?? null;
        if (! is_string($uuid) || $uuid === '') {
            throw new RuntimeException('Expected update source UUID.');
        }

        return $this->ownsIndex($source, $this->retiredAlias($name), $uuid);
    }

    protected function releaseUpdate(string $source, string $destination, bool $sourceWasWriteBlocked): void
    {
        $owner = $this->updateSourceAlias($destination);
        try {
            if (! $sourceWasWriteBlocked) {
                // This alias disappears with this attempt. A replayed failure
                // cannot reopen writes on behalf of the next update.
                $this->indexAPICall($owner.'/_settings', 'PUT', ['index' => ['blocks.write' => false]]);
            }

            $this->applyAliasActions($owner, [
                ['remove' => ['index' => $source, 'alias' => $owner, 'must_exist' => true]],
                ['remove' => ['index' => $destination, 'alias' => $this->updateLock($source), 'must_exist' => true]],
            ]);
        } catch (ElasticsearchException $elasticsearchException) {
            if ($elasticsearchException->getCode() !== 404) {
                throw $elasticsearchException;
            }

            // The source may have been deleted. Release this destination's
            // lock so a replacement source with the same name can be updated.
            try {
                $this->deleteAlias($destination, $this->updateLock($source));
            } catch (ElasticsearchException $cleanupError) {
                if ($cleanupError->getCode() !== 404) {
                    throw $cleanupError;
                }
            }
        }
    }

    protected function releaseBlockingUpdate(
        string $source,
        string $oldAlias,
        string $destination,
        string $sourceUuid,
        string $destinationUuid,
        ?string $copyAlias,
        bool $unblock,
        ?string $knownTask = null,
    ): void {
        $owner = $this->blockingSourceAlias($destination);
        $lock = $this->updateLock($source);
        $owners = $this->aliasSources($owner);

        if (count($owners) !== 1 || ! array_key_exists($source, $owners)) {
            $this->discardUnclaimed($source, $sourceUuid, $destination, $destinationUuid);

            return;
        }

        $sources = $this->checkRetirementSources([$source], $oldAlias, copyDocuments: false, owner: $owner);
        if (response_value($sources[$source] ?? [], 'settings.index.uuid') !== $sourceUuid) {
            throw new RuntimeException('Source was replaced before releasing the update.');
        }

        $this->verifyCopyTarget($source, $destination, $destinationUuid, $copyAlias);

        if ($unblock) {
            try {
                $this->indexAPICall($owner.'/_settings', 'PUT', ['index' => ['blocks.write' => false]]);
            } catch (ElasticsearchException $elasticsearchException) {
                if ($elasticsearchException->json('type') !== 'index_not_found_exception') {
                    throw $elasticsearchException;
                }
            }
        }

        $actions = [
            ['remove' => ['index' => $source, 'alias' => $owner, 'must_exist' => true]],
            ['remove' => ['index' => $destination, 'alias' => $lock, 'must_exist' => true]],
        ];

        if ($copyAlias !== null) {
            $actions[] = ['remove' => ['index' => $destination, 'alias' => $copyAlias, 'must_exist' => true]];
            $actions[] = ['add' => ['index' => $destination, 'alias' => $this->updateAbandonedAlias($sourceUuid), 'is_hidden' => true]];
            $this->applyAliasActions($owner, $actions);
            $this->cleanAbandoned($source, $sourceUuid, $knownTask !== null ? [$destination, $knownTask] : null);

            return;
        }

        try {
            $this->applyAliasActions($owner, $actions);
        } catch (ElasticsearchException $elasticsearchException) {
            if (! in_array($elasticsearchException->json('type'), ['aliases_not_found_exception', 'index_not_found_exception'], true)) {
                throw $elasticsearchException;
            }
        }
    }

    protected function restoreReindexSettings(
        string $index,
        ?int $replicas,
        ?string $refresh,
        array $deferredBlocks = [],
        ?string $finalPipeline = null,
    ): void {
        $serverless = $this->elasticsearchConnection->isServerless();
        $settings = ['refresh_interval' => $refresh ?? ($serverless ? '5s' : '1s')];

        foreach (array_diff($deferredBlocks, NewIndex::METADATA_BLOCKS) as $block) {
            $settings[$block] = true;
        }

        if (! $serverless && $replicas !== null) {
            $settings['number_of_replicas'] = $replicas;
        }

        if ($finalPipeline !== null) {
            $settings['final_pipeline'] = $finalPipeline;
        }

        $response = $this->indexAPICall($index.'/_settings', 'PUT', $settings);

        if ($response->json('acknowledged') !== true) {
            throw new RuntimeException(sprintf("Destination settings for '%s' were not acknowledged.", $index));
        }
    }

    protected function restoreMetadataBlocks(string $index, array $deferredBlocks, ?array $raw = null): void
    {
        $blocks = array_intersect(NewIndex::METADATA_BLOCKS, $deferredBlocks);
        if ($blocks === []) {
            return;
        }

        if ($raw !== null) {
            $allEnabled = true;
            foreach ($blocks as $block) {
                $setting = substr($block, 7);
                if (! in_array(response_value($raw, 'settings.index.blocks.'.$setting), [true, 'true'], true)) {
                    $allEnabled = false;
                    break;
                }
            }

            if ($allEnabled) {
                return;
            }
        }

        // Only the index. spelling may change a block the index already has.
        $this->indexAPICall($index.'/_settings', 'PUT', ['index' => array_fill_keys($blocks, true)]);
    }

    protected function assertReindexSucceeded(mixed $result): void
    {
        // An update in the empty destination means two source documents shared its ID and shard.
        if (! is_array($result) || ($result['failures'] ?? null) !== []
            || ($result['timed_out'] ?? null) !== false || ($result['updated'] ?? 0) > 0) {
            throw new RuntimeException('Reindex did not complete successfully.');
        }
    }

    protected function refreshIndex(string $name): void
    {
        $this->indexAPICall($name.'/_refresh', 'POST');
    }
}
