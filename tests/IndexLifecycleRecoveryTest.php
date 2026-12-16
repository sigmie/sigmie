<?php

declare(strict_types=1);

namespace Sigmie\Tests;

use GuzzleHttp\Psr7\Response as PsrResponse;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sigmie\Base\Contracts\ElasticsearchConnection;
use Sigmie\Base\Contracts\ElasticsearchRequest;
use Sigmie\Base\Contracts\ElasticsearchResponse;
use Sigmie\Base\Drivers\Elasticsearch;
use Sigmie\Base\Drivers\Opensearch;
use Sigmie\Base\ElasticsearchException;
use Sigmie\Document\AliveCollection;
use Sigmie\Index\AliasedIndex;
use Sigmie\Index\IndexRebuild;
use Sigmie\Index\IndexUpdateTask;
use Sigmie\Index\NewIndex;
use Sigmie\Index\RebuildLost;
use Sigmie\Index\UpdateIndex;
use Sigmie\Sigmie;
use Sigmie\Tests\Support\FakeLifecycleCluster;

class IndexLifecycleRecoveryTest extends TestCase
{
    public function test_blocking_update_uses_uppercase_copy_alias_with_require_alias_and_cleans_up(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], count: 5);

        $index = new AliasedIndex('source', 'movies');
        $index->setElasticsearchConnection($cluster);

        $updated = $index->update(fn (UpdateIndex $update): UpdateIndex => $update->replicas(1));

        $reindexReq = array_values(array_filter(
            $cluster->requests,
            fn (array $req): bool => $req['method'] === 'POST' && $req['path'] === '/_reindex',
        ));
        $this->assertCount(1, $reindexReq);
        $this->assertStringContainsString('wait_for_completion=false', $reindexReq[0]['query']);
        $this->assertStringContainsString('require_alias=true', $reindexReq[0]['query']);
        $this->assertStringStartsWith('.sigmie-update-copy-A-', $reindexReq[0]['body']['dest']['index']);

        $this->assertArrayNotHasKey('source', $cluster->indices);
        $this->assertSame([$updated->name], array_keys($cluster->indices));
        $this->assertSame(['movies'], array_keys($cluster->indices[$updated->name]['aliases']));
        $this->assertSame(5, $cluster->indices[$updated->name]['count']);
        $this->assertArrayNotHasKey(NewIndex::UPDATE_RECORD, $updated->mappings->meta());
    }

    public function test_blocking_update_recovers_after_crash_during_copy_polling(): void
    {
        $cluster = new FakeLifecycleCluster;
        $sourceUuid = $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], count: 7);
        $crashed = false;
        $reindexCalls = 0;

        $cluster->intercept(function (string $method, string $path) use (&$crashed, &$reindexCalls): ?array {
            if ($method === 'POST' && $path === '/_reindex') {
                $reindexCalls++;
            }

            if ($method === 'GET' && str_starts_with($path, '/_tasks/') && ! $crashed) {
                $crashed = true;

                throw new RuntimeException('Worker crashed while polling');
            }

            return null;
        });

        $configure = fn (UpdateIndex $update): UpdateIndex => $update->replicas(1);

        $firstHandle = new AliasedIndex('source', 'movies', raw: ['settings' => ['index' => ['uuid' => $sourceUuid]]]);
        $firstHandle->setElasticsearchConnection($cluster);

        try {
            $firstHandle->update($configure);
            $this->fail('Expected simulated crash while polling.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('Worker crashed while polling', $runtimeException->getMessage());
        }

        // Fresh handle with no in-memory state resumes polling the exact same task without re-copying.
        $freshHandle = new AliasedIndex('source', 'movies', raw: ['settings' => ['index' => ['uuid' => $sourceUuid]]]);
        $freshHandle->setElasticsearchConnection($cluster);

        $updated = $freshHandle->update($configure);

        $this->assertSame(1, $reindexCalls);
        $this->assertArrayNotHasKey('source', $cluster->indices);
        $this->assertSame([$updated->name], array_keys($cluster->indices));
        $this->assertSame(7, $cluster->indices[$updated->name]['count']);
    }

    public function test_blocking_update_recovers_after_crash_before_task_recorded(): void
    {
        $cluster = new FakeLifecycleCluster;
        $sourceUuid = $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], count: 3);
        $firstDest = null;
        $crashed = false;

        $cluster->intercept(function (string $method, string $path) use (&$firstDest, &$crashed): ?array {
            if ($method === 'PUT' && ! str_contains(ltrim($path, '/'), '/') && $firstDest === null) {
                $firstDest = ltrim($path, '/');
            }

            if ($method === 'POST' && $path === '/_reindex' && ! $crashed) {
                $crashed = true;

                // Unconfirmed 500 without structured ES error leaves the claimed destination in place.
                throw new ElasticsearchException(['type' => 'Request failed with code 500.'], 500);
            }

            return null;
        });

        $configure = fn (UpdateIndex $update): UpdateIndex => $update;

        $handle1 = new AliasedIndex('source', 'movies', raw: ['settings' => ['index' => ['uuid' => $sourceUuid]]]);
        $handle1->setElasticsearchConnection($cluster);

        try {
            $handle1->update($configure);
            $this->fail('Expected unconfirmed 500 error.');
        } catch (ElasticsearchException $elasticsearchException) {
            $this->assertSame(500, $elasticsearchException->getCode());
        }

        $this->assertNotNull($firstDest);
        $this->assertArrayHasKey($firstDest, $cluster->indices);

        // Fresh handle atomically transfers the lock to a new destination and deletes the abandoned first destination.
        $handle2 = new AliasedIndex('source', 'movies', raw: ['settings' => ['index' => ['uuid' => $sourceUuid]]]);
        $handle2->setElasticsearchConnection($cluster);

        $updated = $handle2->update($configure);

        $this->assertNotSame($firstDest, $updated->name);
        $this->assertArrayNotHasKey($firstDest, $cluster->indices);
        $this->assertArrayNotHasKey('source', $cluster->indices);
        $this->assertSame([$updated->name], array_keys($cluster->indices));
        $this->assertContains($firstDest, $cluster->deleted);
    }

    public function test_blocking_update_recovers_automatically_from_lost_submission_acknowledgement(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], count: 4);

        $reindexAttempts = 0;
        $created = [];

        $cluster->intercept(function (string $method, string $path) use (&$reindexAttempts, &$created): ?array {
            if ($method === 'PUT' && ! str_contains(ltrim($path, '/'), '/')) {
                $created[] = ltrim($path, '/');
            }

            if ($method === 'POST' && $path === '/_reindex' && ++$reindexAttempts === 1) {
                throw new ElasticsearchException(['type' => 'Request failed with code 504.'], 504);
            }

            return null;
        });

        $index = new AliasedIndex('source', 'movies');
        $index->setElasticsearchConnection($cluster);

        $updated = $index->update(fn (UpdateIndex $update): UpdateIndex => $update);

        $this->assertSame(2, $reindexAttempts);
        $this->assertCount(2, $created);
        $this->assertSame($created[1], $updated->name);
        $this->assertArrayNotHasKey($created[0], $cluster->indices);
        $this->assertArrayNotHasKey('source', $cluster->indices);
    }

    public function test_blocking_update_recovers_when_task_result_expires_during_poll_and_cancels_stale_task(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], count: 6);

        $pollCalls = 0;

        $cluster->intercept(function (string $method, string $path, array $body, string $query) use (&$pollCalls, $cluster): ?array {
            if ($method === 'GET' && $path === '/_tasks/node:1' && str_contains($query, 'wait_for_completion=true') && ++$pollCalls === 1) {
                // Make the stale task appear still running for the subsequent cancel probe,
                // while returning 404 to the wait poll to trigger abandonment + retry.
                $cluster->tasks['node:1']['completed'] = false;

                throw new ElasticsearchException(['type' => 'resource_not_found_exception'], 404);
            }

            return null;
        });

        $index = new AliasedIndex('source', 'movies');
        $index->setElasticsearchConnection($cluster);

        $updated = $index->update(fn (UpdateIndex $update): UpdateIndex => $update);

        $this->assertContains('node:1', $cluster->cancelledTasks);
        $this->assertSame([$updated->name], array_keys($cluster->indices));
        $this->assertSame(6, $cluster->indices[$updated->name]['count']);
    }

    public function test_blocking_update_recovers_after_crash_when_copy_already_marked_ready(): void
    {
        $cluster = new FakeLifecycleCluster;
        $sourceUuid = $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], count: 9);
        $crashedAtCutover = false;
        $reindexCalls = 0;

        $cluster->intercept(function (string $method, string $path, array $body) use (&$crashedAtCutover, &$reindexCalls): ?array {
            if ($method === 'POST' && $path === '/_reindex') {
                $reindexCalls++;
            }

            if ($method === 'POST' && $path === '/_aliases' && ! $crashedAtCutover) {
                foreach ($body['actions'] ?? [] as $action) {
                    if (($action['add']['alias'] ?? null) === 'movies') {
                        $crashedAtCutover = true;

                        throw new RuntimeException('Crashed right before cutover');
                    }
                }
            }

            return null;
        });

        $configure = fn (UpdateIndex $update): UpdateIndex => $update;

        $handle1 = new AliasedIndex('source', 'movies', raw: ['settings' => ['index' => ['uuid' => $sourceUuid]]]);
        $handle1->setElasticsearchConnection($cluster);

        try {
            $handle1->update($configure);
            $this->fail('Expected crash before cutover.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('Crashed right before cutover', $runtimeException->getMessage());
        }

        // Fresh handle skips polling and reindex and resumes straight at cutover.
        $handle2 = new AliasedIndex('source', 'movies', raw: ['settings' => ['index' => ['uuid' => $sourceUuid]]]);
        $handle2->setElasticsearchConnection($cluster);

        $updated = $handle2->update($configure);

        $this->assertSame(1, $reindexCalls);
        $this->assertSame([$updated->name], array_keys($cluster->indices));
        $this->assertSame(9, $cluster->indices[$updated->name]['count']);
    }

    public function test_blocking_update_recovers_post_cutover_finish_marker_across_fresh_handles(): void
    {
        $cluster = new FakeLifecycleCluster;
        $sourceUuid = $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]]);
        $failedDelete = false;
        $dest = null;

        $cluster->intercept(function (string $method, string $path) use (&$failedDelete, &$dest): ?array {
            if ($method === 'PUT' && ! str_contains(ltrim($path, '/'), '/')) {
                $dest = ltrim($path, '/');
            }

            if ($method === 'DELETE' && $path === '/source' && ! $failedDelete) {
                $failedDelete = true;

                throw new RuntimeException('Network failure deleting retired source');
            }

            return null;
        });

        $configure = fn (UpdateIndex $update): UpdateIndex => $update;

        $handle1 = new AliasedIndex('source', 'movies', raw: ['settings' => ['index' => ['uuid' => $sourceUuid]]]);
        $handle1->setElasticsearchConnection($cluster);

        try {
            $handle1->update($configure);
            $this->fail('Expected failure deleting retired source.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('Network failure deleting retired source', $runtimeException->getMessage());
        }

        $finishAlias = '.sigmie-update-finish-'.hash('sha256', (string) $dest);
        $this->assertArrayHasKey($finishAlias, $cluster->indices[$dest]['aliases']);
        $this->assertArrayHasKey('source', $cluster->indices);

        // A brand new handle (no in-memory state) discovers the persistent finish marker and completes cleanup.
        $handle2 = new AliasedIndex('source', 'movies', raw: ['settings' => ['index' => ['uuid' => $sourceUuid]]]);
        $handle2->setElasticsearchConnection($cluster);

        $updated = $handle2->update($configure);

        $this->assertSame($dest, $updated->name);
        $this->assertArrayNotHasKey('source', $cluster->indices);
        $this->assertArrayNotHasKey($finishAlias, $cluster->indices[$dest]['aliases']);
    }

    public function test_blocking_update_rejects_mismatched_definition_during_recovery(): void
    {
        $cluster = new FakeLifecycleCluster;
        $sourceUuid = $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]]);
        $crashed = false;

        $cluster->intercept(function (string $method, string $path) use (&$crashed): ?array {
            if ($method === 'GET' && str_starts_with($path, '/_tasks/') && ! $crashed) {
                $crashed = true;

                throw new RuntimeException('Crash during first update');
            }

            return null;
        });

        $handle1 = new AliasedIndex('source', 'movies', raw: ['settings' => ['index' => ['uuid' => $sourceUuid]]]);
        $handle1->setElasticsearchConnection($cluster);

        try {
            $handle1->update(fn (UpdateIndex $update): UpdateIndex => $update->replicas(1));
            $this->fail('Expected crash.');
        } catch (RuntimeException) {
        }

        $handle2 = new AliasedIndex('source', 'movies', raw: ['settings' => ['index' => ['uuid' => $sourceUuid]]]);
        $handle2->setElasticsearchConnection($cluster);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Index update belongs to a different definition or owner.');

        $handle2->update(fn (UpdateIndex $update): UpdateIndex => $update->replicas(2));
    }

    public function test_blocking_update_claim_failure_deletes_unclaimed_destination(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]]);
        // Competing update already holds the write lock for 'source'.
        $lock = '.sigmie-update-lock-'.hash('sha256', 'source');
        $cluster->seedIndex('competing_dest', aliases: [$lock => ['is_hidden' => true, 'is_write_index' => true]]);

        $index = new AliasedIndex('source', 'movies');
        $index->setElasticsearchConnection($cluster);

        try {
            $index->update(fn (UpdateIndex $update): UpdateIndex => $update);
            $this->fail('Expected competing lock error.');
        } catch (ElasticsearchException $elasticsearchException) {
            $this->assertSame(400, $elasticsearchException->getCode());
        }

        // Only source and competing_dest remain — our unclaimed destination was cleaned up.
        $this->assertSame(['source', 'competing_dest'], array_keys($cluster->indices));
    }

    public function test_async_update_claim_failure_deletes_unclaimed_destination(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]]);

        $lock = '.sigmie-update-lock-'.hash('sha256', 'source');
        $cluster->seedIndex('competing_dest', aliases: [$lock => ['is_hidden' => true, 'is_write_index' => true]]);

        $index = new AliasedIndex('source', 'movies');
        $index->setElasticsearchConnection($cluster);

        try {
            $index->asyncUpdate(fn (UpdateIndex $update): UpdateIndex => $update);
            $this->fail('Expected competing lock error.');
        } catch (ElasticsearchException $elasticsearchException) {
            $this->assertSame(400, $elasticsearchException->getCode());
        }

        $this->assertSame(['source', 'competing_dest'], array_keys($cluster->indices));
    }

    public function test_update_task_rejects_mismatched_reindex_task_identity(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], settings: ['blocks' => ['write' => 'true']]);
        $cluster->seedIndex('dest');
        $cluster->tasks['node:wrong'] = [
            'completed' => true,
            'task' => [
                'action' => 'indices:data/write/reindex',
                'description' => 'reindex from [other_source] to [other_dest]',
            ],
            'response' => ['failures' => [], 'timed_out' => false],
        ];

        $task = new IndexUpdateTask($cluster, 'source', 'dest', 'movies', 'movies', 0, task: 'node:wrong');

        try {
            $task->finish();
            $this->fail('Expected mismatched task identity rejection.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('Completed reindex task does not match the packed physical indices.', $runtimeException->getMessage());
        }

        // Source remains live and write-blocked (never unblocked or swapped).
        $this->assertSame('true', $cluster->indices['source']['settings']['index']['blocks']['write']);
        $this->assertArrayHasKey('movies', $cluster->indices['source']['aliases']);
    }

    public function test_update_task_accepts_es7_doc_type_in_task_description(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], settings: ['blocks' => ['write' => 'true']], count: 2);
        $cluster->seedIndex('dest', count: 2);
        $cluster->tasks['node:es7'] = [
            'completed' => true,
            'task' => [
                'action' => 'indices:data/write/reindex',
                'description' => 'reindex from [source] to [dest][_doc]',
            ],
            'response' => ['failures' => [], 'timed_out' => false],
        ];

        $task = new IndexUpdateTask($cluster, 'source', 'dest', 'movies', 'movies', 0, task: 'node:es7');

        $this->assertSame('dest', $task->finish()->name);
    }

    public function test_update_task_does_not_unblock_source_when_wrong_task_failed(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], settings: ['blocks' => ['write' => 'true']]);
        $cluster->tasks['node:wrong-fail'] = [
            'completed' => true,
            'task' => [
                'action' => 'indices:data/write/reindex',
                'description' => 'reindex from [unrelated] to [other]',
            ],
            'response' => [
                'timed_out' => false,
                'failures' => [['status' => 400, 'cause' => ['type' => 'mapper_parsing_exception']]],
            ],
        ];

        $task = new IndexUpdateTask($cluster, 'source', 'dest', 'movies', 'movies', 0, task: 'node:wrong-fail');

        try {
            $task->isCompleted();
            $this->fail('Expected reindex failure.');
        } catch (ElasticsearchException) {
            $this->assertSame('true', $cluster->indices['source']['settings']['index']['blocks']['write']);
        }
    }

    public function test_external_update_finish_rejects_unblocked_source(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], count: 2);
        $cluster->seedIndex('dest', count: 2);
        $cluster->tasks['node:1'] = [
            'completed' => true,
            'task' => ['action' => 'indices:data/write/reindex', 'description' => 'reindex from [source] to [dest]'],
            'response' => ['failures' => [], 'timed_out' => false],
        ];

        $task = new IndexUpdateTask($cluster, 'source', 'dest', 'movies', 'movies', 0, task: 'node:1');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Source writes must stay blocked until an external update is promoted.');

        $task->finish();
    }

    public function test_external_update_finish_rejects_mismatched_document_count(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], settings: ['blocks' => ['write' => 'true']], count: 5);
        $cluster->seedIndex('dest', count: 3);
        $cluster->tasks['node:1'] = [
            'completed' => true,
            'task' => ['action' => 'indices:data/write/reindex', 'description' => 'reindex from [source] to [dest]'],
            'response' => ['failures' => [], 'timed_out' => false],
        ];

        $task = new IndexUpdateTask($cluster, 'source', 'dest', 'movies', 'movies', 0, task: 'node:1');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('External reindex did not copy the full source document count.');

        $task->finish();
    }

    public function test_external_update_finish_rejects_destination_with_existing_alias(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], settings: ['blocks' => ['write' => 'true']], count: 2);
        $cluster->seedIndex('dest', aliases: ['other_alias' => []], count: 2);
        $cluster->tasks['node:1'] = [
            'completed' => true,
            'task' => ['action' => 'indices:data/write/reindex', 'description' => 'reindex from [source] to [dest]'],
            'response' => ['failures' => [], 'timed_out' => false],
        ];

        $task = new IndexUpdateTask($cluster, 'source', 'dest', 'movies', 'movies', 0, task: 'node:1');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Packed update destination already serves an alias.');

        $task->finish();
    }

    public function test_external_update_rolls_back_lock_when_post_claim_verification_fails(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], settings: ['blocks' => ['write' => 'true']], count: 2);
        $cluster->seedIndex('dest', count: 2);
        $cluster->tasks['node:1'] = [
            'completed' => true,
            'task' => ['action' => 'indices:data/write/reindex', 'description' => 'reindex from [source] to [dest]'],
            'response' => ['failures' => [], 'timed_out' => false],
        ];

        $reopened = false;
        $cluster->intercept(function (string $method, string $path, array $body) use (&$reopened, $cluster): ?array {
            // Simulate source writes reopening immediately after external lock claim commits.
            if ($method === 'GET' && $path === '/source' && ! $reopened) {
                $owner = '.sigmie-update-external-'.hash('sha256', "node:1\0dest");
                if (array_key_exists($owner, $cluster->indices['source']['aliases'])) {
                    $reopened = true;
                    $cluster->indices['source']['settings']['index']['blocks']['write'] = 'false';
                }
            }

            return null;
        });

        $task = new IndexUpdateTask($cluster, 'source', 'dest', 'movies', 'movies', 0, task: 'node:1');

        try {
            $task->finish();
            $this->fail('Expected post-claim write-block check to fail.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('Source writes reopened before the external update could claim its lock.', $runtimeException->getMessage());
        }

        // Neither the external owner alias nor the update lock alias may leak.
        $this->assertSame(['movies'], array_keys($cluster->indices['source']['aliases']));
        $this->assertSame([], $cluster->indices['dest']['aliases']);
    }

    public function test_external_restore_writes_refuses_to_unblock_when_another_update_owns_source(): void
    {
        $cluster = new FakeLifecycleCluster;
        $competingOwner = '.sigmie-update-source-'.hash('sha256', 'other_dest');
        $cluster->seedIndex(
            'source',
            aliases: ['movies' => ['is_write_index' => true], $competingOwner => ['is_hidden' => true]],
            settings: ['blocks' => ['write' => 'true']],
        );
        $cluster->tasks['node:1'] = [
            'completed' => true,
            'task' => ['action' => 'indices:data/write/reindex', 'description' => 'reindex from [source] to [dest]'],
            'response' => ['failures' => [], 'timed_out' => false, 'updated' => 1],
        ];

        $task = new IndexUpdateTask($cluster, 'source', 'dest', 'movies', 'movies', 0, task: 'node:1');

        try {
            $task->isCompleted();
            $this->fail('Expected reindex failure.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('Reindex did not complete successfully.', $runtimeException->getMessage());
        }

        $this->assertSame('true', $cluster->indices['source']['settings']['index']['blocks']['write']);
    }

    /**
     * @dataProvider invalidPackedUpdates
     */
    public function test_unpack_rejects_invalid_packed_payloads(array $overrides, string $expectedMessage): void
    {
        $connection = $this->createMock(ElasticsearchConnection::class);
        $connection->expects($this->never())->method('__invoke');

        $packed = array_merge([
            'source' => 'source',
            'dest' => 'dest',
            'old_alias' => 'movies',
            'new_alias' => 'movies',
            'requested_replicas' => 0,
            'task' => 'node:1',
        ], $overrides);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expectedMessage);

        IndexUpdateTask::unpack($connection, $packed);
    }

    public static function invalidPackedUpdates(): array
    {
        return [
            'same source and dest' => [['dest' => 'source'], 'distinct physical indices'],
            'uppercase source' => [['source' => 'Source'], 'distinct physical indices'],
            'uppercase dest' => [['dest' => 'Dest'], 'distinct physical indices'],
            'alias equals source' => [['old_alias' => 'source'], 'distinct physical indices'],
            'alias equals dest' => [['new_alias' => 'dest'], 'distinct physical indices'],
            'reserved old_alias' => [['old_alias' => '.sigmie-update-lock-abc'], 'reserved lifecycle alias'],
            'reserved new_alias' => [['new_alias' => '.sigmie-retired-abc'], 'reserved lifecycle alias'],
            'wildcard source' => [['source' => 'movies*'], 'literal index or alias name'],
            'path traversal dest' => [['dest' => '../other'], 'literal index or alias name'],
            'non-bool owns_update_lock' => [['owns_update_lock' => 'yes'], 'Invalid packed update lock ownership.'],
            'negative replicas' => [['requested_replicas' => -1], 'Invalid update replica count.'],
            'unknown deferred block' => [['deferred_blocks' => ['blocks.unknown']], 'Invalid packed update deferred blocks.'],
            'non-bool write block state' => [['source_was_write_blocked' => 'true'], 'Invalid packed update write block state.'],
            'non-string final pipeline' => [['final_pipeline' => ['bad']], 'Invalid packed update final pipeline.'],
        ];
    }

    public function test_read_only_allow_delete_is_deferred_until_after_cutover_in_blocking_update(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], count: 3);

        $index = new AliasedIndex('source', 'movies');
        $index->setElasticsearchConnection($cluster);

        // FakeLifecycleCluster rejects POST /_aliases when blocks.read_only_allow_delete is active.
        $updated = $index->update(fn (UpdateIndex $update): UpdateIndex => $update->config('blocks.read_only_allow_delete', true));

        $this->assertSame('true', $cluster->indices[$updated->name]['settings']['index']['blocks']['read_only_allow_delete'] ?? null);
        $this->assertArrayNotHasKey('source', $cluster->indices);
        $this->assertSame(['movies'], array_keys($cluster->indices[$updated->name]['aliases']));
    }

    public function test_read_only_allow_delete_recovers_post_cutover_crash_before_source_delete(): void
    {
        $cluster = new FakeLifecycleCluster;
        $sourceUuid = $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], count: 2);
        $crashed = false;
        $dest = null;

        $cluster->intercept(function (string $method, string $path) use (&$crashed, &$dest): ?array {
            if ($method === 'PUT' && ! str_contains(ltrim($path, '/'), '/')) {
                $dest = ltrim($path, '/');
            }

            if ($method === 'DELETE' && $path === '/source' && ! $crashed) {
                $crashed = true;

                throw new RuntimeException('Crashed after restoring metadata block');
            }

            return null;
        });

        $configure = fn (UpdateIndex $update): UpdateIndex => $update->config('blocks.read_only_allow_delete', true);

        $handle1 = new AliasedIndex('source', 'movies', raw: ['settings' => ['index' => ['uuid' => $sourceUuid]]]);
        $handle1->setElasticsearchConnection($cluster);

        try {
            $handle1->update($configure);
            $this->fail('Expected crash during post-cutover retirement.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('Crashed after restoring metadata block', $runtimeException->getMessage());
        }

        // Finish alias was already removed before restoring blocks.read_only_allow_delete,
        // while the retired source remains as the durable recovery marker.
        $this->assertSame(['movies'], array_keys($cluster->indices[$dest]['aliases']));
        $this->assertSame('true', $cluster->indices[$dest]['settings']['index']['blocks']['read_only_allow_delete'] ?? null);
        $this->assertArrayHasKey('source', $cluster->indices);

        $handle2 = new AliasedIndex('source', 'movies', raw: ['settings' => ['index' => ['uuid' => $sourceUuid]]]);
        $handle2->setElasticsearchConnection($cluster);

        $updated = $handle2->update($configure);

        $this->assertSame($dest, $updated->name);
        $this->assertArrayNotHasKey('source', $cluster->indices);
    }

    public function test_read_only_allow_delete_is_deferred_in_async_update_and_rebuild(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], count: 2);

        $index = new AliasedIndex('source', 'movies');
        $index->setElasticsearchConnection($cluster);

        $asyncUpdated = $index->asyncUpdate(
            fn (UpdateIndex $update): UpdateIndex => $update->config('blocks.read_only_allow_delete', true),
        )->finish();

        $this->assertSame('true', $cluster->indices[$asyncUpdated->name]['settings']['index']['blocks']['read_only_allow_delete'] ?? null);
        $this->assertArrayNotHasKey('source', $cluster->indices);

        // Also verify IndexRebuild::finish() defers blocks.read_only_allow_delete past moveAlias().
        $cluster2 = new FakeLifecycleCluster;
        $cluster2->seedIndex('old_gen', aliases: ['books' => ['is_write_index' => true]], count: 1);

        $rebuild = (new NewIndex($cluster2))->alias('books')->config('blocks.read_only_allow_delete', true)->startRebuild();
        $cluster2->indices[$rebuild->name]['count'] = 1;
        $promoted = $rebuild->finish(1);

        $this->assertSame('true', $cluster2->indices[$promoted->name]['settings']['index']['blocks']['read_only_allow_delete'] ?? null);
        $this->assertArrayNotHasKey('old_gen', $cluster2->indices);
    }

    public function test_list_indices_omits_dataset_size_on_opensearch(): void
    {
        $queries = [];
        $connection = $this->createMock(ElasticsearchConnection::class);
        $connection->method('driver')->willReturn(new Opensearch);
        $connection->method('__invoke')->willReturnCallback(function (ElasticsearchRequest $request) use (&$queries): ElasticsearchResponse {
            $path = $request->getUri()->getPath();
            if (str_starts_with($path, '/_cat/indices')) {
                $queries[] = $request->getUri()->getQuery();

                return $request->response(new PsrResponse(200, [], json_encode([[
                    'index' => 'movies', 'health' => 'green', 'status' => 'open', 'uuid' => 'os-uuid',
                    'pri' => '1', 'rep' => '0', 'docs.count' => '0', 'docs.deleted' => '0',
                    'store.size' => '5mb', 'pri.store.size' => '5mb', 'creation.date.string' => '2026-01-01T00:00:00.000Z',
                ]], JSON_THROW_ON_ERROR)));
            }

            return $request->response(new PsrResponse(200, [], '[]'));
        });

        [$listed] = (new Sigmie($connection))->indices('movies');

        $this->assertCount(1, $queries);
        $this->assertStringNotContainsString('dataset.size', $queries[0]);
        $this->assertSame('5mb', $listed->datasetSize);
    }

    public function test_list_indices_falls_back_without_dataset_size_on_older_elasticsearch(): void
    {
        $queries = [];
        $connection = $this->createMock(ElasticsearchConnection::class);
        $connection->method('driver')->willReturn(new Elasticsearch);
        $connection->method('__invoke')->willReturnCallback(function (ElasticsearchRequest $request) use (&$queries): ElasticsearchResponse {
            $path = $request->getUri()->getPath();
            if (str_starts_with($path, '/_cat/indices')) {
                $query = $request->getUri()->getQuery();
                $queries[] = $query;
                if (str_contains($query, 'dataset.size')) {
                    throw new ElasticsearchException(['type' => 'illegal_argument_exception', 'reason' => 'Unrecognized parameter: dataset.size'], 400);
                }

                return $request->response(new PsrResponse(200, [], json_encode([[
                    'index' => 'movies', 'health' => 'green', 'status' => 'open', 'uuid' => 'es7-uuid',
                    'pri' => '1', 'rep' => '0', 'docs.count' => '0', 'docs.deleted' => '0',
                    'store.size' => '8mb', 'pri.store.size' => '4mb', 'creation.date.string' => '2026-01-01T00:00:00.000Z',
                ]], JSON_THROW_ON_ERROR)));
            }

            return $request->response(new PsrResponse(200, [], '[]'));
        });

        [$listed] = (new Sigmie($connection))->indices('movies');

        $this->assertCount(2, $queries);
        $this->assertStringContainsString('dataset.size', $queries[0]);
        $this->assertStringNotContainsString('dataset.size', $queries[1]);
        $this->assertSame('4mb', $listed->datasetSize);
    }

    public function test_delete_documents_chunks_payloads_at_5mib(): void
    {
        $batchSizes = [];
        $deletedIds = [];
        $connection = $this->createMock(ElasticsearchConnection::class);
        $connection->method('driver')->willReturn(new Elasticsearch);
        $connection->method('__invoke')->willReturnCallback(function (ElasticsearchRequest $request) use (&$batchSizes, &$deletedIds): ElasticsearchResponse {
            $raw = (string) $request->getBody();
            $batchSizes[] = strlen($raw);
            $items = [];
            foreach (explode("\n", trim($raw)) as $line) {
                $op = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $id = $op['delete']['_id'];
                $deletedIds[] = $id;
                $items[] = ['delete' => ['_id' => $id, 'status' => 200, 'result' => 'deleted']];
            }

            return $request->response(new PsrResponse(200, [], json_encode(['errors' => false, 'items' => $items], JSON_THROW_ON_ERROR)));
        });

        // Build ~6 MiB of delete operations (12,000 IDs of ~512 bytes each).
        $ids = [];
        $pad = str_repeat('a', 490);
        for ($i = 0; $i < 12000; $i++) {
            $ids[] = sprintf('%s-%06d', $pad, $i);
        }

        $collection = new AliveCollection('movies', $connection);
        $this->assertTrue($collection->remove($ids));
        $this->assertGreaterThan(1, count($batchSizes));
        foreach ($batchSizes as $bytes) {
            $this->assertLessThanOrEqual(5 * 1024 * 1024, $bytes);
        }

        $this->assertSame($ids, $deletedIds);
    }

    public function test_delete_documents_halves_batch_on_http_413(): void
    {
        $attempts = [];
        $connection = $this->createMock(ElasticsearchConnection::class);
        $connection->method('driver')->willReturn(new Elasticsearch);
        $connection->method('__invoke')->willReturnCallback(function (ElasticsearchRequest $request) use (&$attempts): ElasticsearchResponse {
            $lines = explode("\n", trim((string) $request->getBody()));
            $attempts[] = count($lines);
            if (count($lines) > 2) {
                throw new ElasticsearchException(['type' => 'request_entity_too_large'], 413);
            }

            $items = [];
            foreach ($lines as $line) {
                $op = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $items[] = ['delete' => ['_id' => $op['delete']['_id'], 'status' => 200, 'result' => 'deleted']];
            }

            return $request->response(new PsrResponse(200, [], json_encode(['errors' => false, 'items' => $items], JSON_THROW_ON_ERROR)));
        });

        $collection = new AliveCollection('movies', $connection);
        $this->assertTrue($collection->remove(['1', '2', '3', '4']));
        $this->assertSame([4, 2, 2], $attempts);
    }

    public function test_delete_documents_rethrows_413_for_single_id(): void
    {
        $error = new ElasticsearchException(['type' => 'request_entity_too_large'], 413);
        $connection = $this->createMock(ElasticsearchConnection::class);
        $connection->method('driver')->willReturn(new Elasticsearch);
        $connection->expects($this->once())->method('__invoke')->willThrowException($error);

        $collection = new AliveCollection('movies', $connection);
        $this->expectExceptionObject($error);

        $collection->remove(['only-one']);
    }

    public function test_aliased_index_delete_enforces_alias_ownership_uuid_and_single_alias(): void
    {
        // 1. Stale alias target -> RebuildLost
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('movies_1', aliases: []);
        $cluster->seedIndex('movies_2', aliases: ['movies' => ['is_write_index' => true]]);

        $stale = new AliasedIndex('movies_1', 'movies');
        $stale->setElasticsearchConnection($cluster);

        try {
            $stale->delete();
            $this->fail('Expected RebuildLost for stale handle.');
        } catch (RebuildLost) {
            $this->assertArrayHasKey('movies_1', $cluster->indices);
            $this->assertArrayHasKey('movies_2', $cluster->indices);
        }

        // 2. Replaced UUID -> rejected
        $cluster2 = new FakeLifecycleCluster;
        $cluster2->seedIndex('movies_1', aliases: ['movies' => ['is_write_index' => true]], uuid: 'new-uuid');

        $oldUuidHandle = new AliasedIndex('movies_1', 'movies', raw: ['settings' => ['index' => ['uuid' => 'old-uuid']]]);
        $oldUuidHandle->setElasticsearchConnection($cluster2);

        try {
            $oldUuidHandle->delete();
            $this->fail('Expected UUID mismatch rejection.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame("Index 'movies_1' was replaced.", $runtimeException->getMessage());
            $this->assertArrayHasKey('movies_1', $cluster2->indices);
        }

        // 3. Extra alias on index -> rejected
        $cluster3 = new FakeLifecycleCluster;
        $cluster3->seedIndex('movies_1', aliases: ['movies' => ['is_write_index' => true], 'extra' => []]);

        $shared = new AliasedIndex('movies_1', 'movies');
        $shared->setElasticsearchConnection($cluster3);

        try {
            $shared->delete();
            $this->fail('Expected extra-alias rejection.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString("also serves alias 'extra'", $runtimeException->getMessage());
            $this->assertArrayHasKey('movies_1', $cluster3->indices);
        }
    }

    public function test_delete_retired_indices_refuses_to_delete_source_that_gained_another_alias(): void
    {
        $cluster = new FakeLifecycleCluster;
        $retired = '.sigmie-retired-'.hash('sha256', 'dest');
        $cluster->seedIndex('source', aliases: [$retired => ['is_hidden' => true], 'other' => []]);
        $cluster->seedIndex('dest', aliases: ['movies' => ['is_write_index' => true]]);

        $rebuild = new IndexRebuild($cluster, 'movies', 'dest', 0, startedOn: ['source']);

        try {
            $rebuild->finish();
            $this->fail('Expected cleanup to reject source that gained another alias.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame("Index 'source' gained another alias before cleanup.", $runtimeException->getMessage());
        }

        $this->assertArrayHasKey('source', $cluster->indices);
    }

    public function test_rebuild_abort_handles_es7_resource_not_found_exception(): void
    {
        $pending = IndexRebuild::pendingAlias('dest');
        $aborted = '.sigmie-rebuild-aborted-'.hash('sha256', 'dest');

        // Case A: abort marker exists -> deletes index.
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('dest', aliases: [$aborted => ['is_hidden' => true]]);
        $cluster->intercept(function (string $method, string $path) use ($pending): ?array {
            if ($method === 'POST' && $path === '/_aliases') {
                throw new ElasticsearchException([
                    'type' => 'resource_not_found_exception',
                    'json' => [
                        'error' => [
                            'root_cause' => [[
                                'type' => 'resource_not_found_exception',
                                'reason' => sprintf('required alias [%s] does not exist', $pending),
                            ]],
                            'type' => 'resource_not_found_exception',
                            'reason' => sprintf('required alias [%s] does not exist', $pending),
                        ],
                    ],
                ], 404);
            }

            return null;
        });

        (new IndexRebuild($cluster, 'movies', 'dest', 0))->abort();
        $this->assertArrayNotHasKey('dest', $cluster->indices);

        // Case B: no abort marker (rebuild was already promoted) -> leaves index intact.
        $cluster2 = new FakeLifecycleCluster;
        $cluster2->seedIndex('dest', aliases: ['movies' => ['is_write_index' => true]]);
        $cluster2->intercept(function (string $method, string $path) use ($pending): ?array {
            if ($method === 'POST' && $path === '/_aliases') {
                throw new ElasticsearchException([
                    'type' => 'resource_not_found_exception',
                    'reason' => sprintf('required alias [%s] does not exist', $pending),
                ], 404);
            }

            return null;
        });

        (new IndexRebuild($cluster2, 'movies', 'dest', 0))->abort();
        $this->assertArrayHasKey('dest', $cluster2->indices);

        // Case C: unrelated resource_not_found_exception is rethrown.
        $unrelated = new ElasticsearchException([
            'type' => 'resource_not_found_exception',
            'reason' => 'some other missing resource',
        ], 404);
        $cluster3 = new FakeLifecycleCluster;
        $cluster3->seedIndex('dest', aliases: ['movies' => ['is_write_index' => true]]);
        $cluster3->intercept(function (string $method, string $path) use ($unrelated): ?array {
            if ($method === 'POST' && $path === '/_aliases') {
                throw $unrelated;
            }

            return null;
        });

        $this->expectExceptionObject($unrelated);
        (new IndexRebuild($cluster3, 'movies', 'dest', 0))->abort();
    }

    public function test_delete_if_exists_uses_strict_alias_matching(): void
    {
        $deleted = [];
        $connection = $this->createMock(ElasticsearchConnection::class);
        $connection->method('driver')->willReturn(new Elasticsearch);
        $connection->method('__invoke')->willReturnCallback(function (ElasticsearchRequest $request) use (&$deleted): ElasticsearchResponse {
            $path = $request->getUri()->getPath();
            if (str_starts_with($path, '/_cat/indices')) {
                return $request->response(new PsrResponse(200, [], json_encode([[
                    'index' => 'physical_1', 'health' => 'green', 'status' => 'open', 'uuid' => 'u1',
                    'pri' => '1', 'rep' => '0', 'docs.count' => '0', 'docs.deleted' => '0',
                    'store.size' => '1kb', 'pri.store.size' => '1kb', 'dataset.size' => '1kb',
                    'creation.date.string' => '2026-01-01T00:00:00.000Z',
                ]], JSON_THROW_ON_ERROR)));
            }

            if ($path === '/_cat/aliases') {
                return $request->response(new PsrResponse(200, [], json_encode([
                    ['index' => 'physical_1', 'alias' => '1'],
                ], JSON_THROW_ON_ERROR)));
            }

            if ($request->getMethod() === 'DELETE') {
                $deleted[] = ltrim($path, '/');
            }

            return $request->response(new PsrResponse(200, [], '{"acknowledged":true}'));
        });

        $this->assertTrue((new Sigmie($connection))->deleteIfExists('01'));
        $this->assertSame([], $deleted);
    }

    public function test_update_rejects_non_positive_max_result_window(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], settings: ['max_result_window' => '0']);

        $index = new AliasedIndex('source', 'movies');
        $index->setElasticsearchConnection($cluster);

        try {
            $index->update(fn (UpdateIndex $update): UpdateIndex => $update);
            $this->fail('Expected non-positive max_result_window rejection on update().');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('Source max_result_window must be positive.', $runtimeException->getMessage());
        }

        try {
            $index->asyncUpdate(fn (UpdateIndex $update): UpdateIndex => $update);
            $this->fail('Expected non-positive max_result_window rejection on asyncUpdate().');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('Source max_result_window must be positive.', $runtimeException->getMessage());
        }
    }

    public function test_blocking_update_surfaces_failure_type_on_async_reindex_version_conflict(): void
    {
        $cluster = new FakeLifecycleCluster;
        $cluster->seedIndex('source', aliases: ['movies' => ['is_write_index' => true]], count: 2);
        $cluster->intercept(function (string $method, string $path, array $body) use ($cluster): ?array {
            if ($method === 'POST' && $path === '/_reindex') {
                $dest = (string) ($body['dest']['index'] ?? '');
                $cluster->tasks['node:conflict'] = [
                    'completed' => true,
                    'task' => [
                        'action' => 'indices:data/write/reindex',
                        'description' => sprintf('reindex from [source] to [%s]', $dest),
                    ],
                    'response' => [
                        'timed_out' => false,
                        'version_conflicts' => 1,
                        'failures' => [[
                            'status' => 409,
                            'cause' => [
                                'type' => 'version_conflict_engine_exception',
                                'reason' => 'document already exists',
                            ],
                        ]],
                    ],
                ];

                return ['task' => 'node:conflict'];
            }

            return null;
        });

        $index = new AliasedIndex('source', 'movies');
        $index->setElasticsearchConnection($cluster);

        try {
            $index->update(fn (UpdateIndex $update): UpdateIndex => $update);
            $this->fail('Expected version_conflict_engine_exception.');
        } catch (ElasticsearchException $elasticsearchException) {
            $this->assertSame(409, $elasticsearchException->getCode());
            $this->assertSame('version_conflict_engine_exception', $elasticsearchException->json('type'));
            $this->assertSame(['source'], array_keys($cluster->indices));
            $this->assertSame('false', $cluster->indices['source']['settings']['index']['blocks']['write'] ?? null);
        }
    }
}
