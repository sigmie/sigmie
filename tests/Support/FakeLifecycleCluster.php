<?php

declare(strict_types=1);

namespace Sigmie\Tests\Support;

use GuzzleHttp\Psr7\Response as PsrResponse;
use Http\Promise\FulfilledPromise;
use Http\Promise\Promise;
use Sigmie\Base\Contracts\ElasticsearchConnection;
use Sigmie\Base\Contracts\ElasticsearchRequest;
use Sigmie\Base\Contracts\ElasticsearchResponse;
use Sigmie\Base\Contracts\SearchEngine;
use Sigmie\Base\Drivers\Elasticsearch;
use stdClass;

/**
 * In-memory Elasticsearch cluster simulator for offline lifecycle and recovery tests.
 *
 * Enforces real cluster invariants: atomic _aliases (must_exist, single write index,
 * metadata/read_only/read_only_allow_delete blocks), require_alias on _reindex,
 * index UUIDs, and task action/description tracking.
 */
class FakeLifecycleCluster implements ElasticsearchConnection
{
    /** @var array<string, array{uuid: string, settings: array<string, mixed>, mappings: array<string, mixed>, aliases: array<string, array<string, mixed>>, count: int}> */
    public array $indices = [];

    /** @var array<string, array<string, mixed>> */
    public array $tasks = [];

    /** @var list<array{method: string, path: string, query: string, body: mixed}> */
    public array $requests = [];

    /** @var list<string> */
    public array $deleted = [];

    /** @var list<string> */
    public array $cancelledTasks = [];

    public ?string $templateFinalPipeline = null;

    private int $uuidCounter = 0;

    private int $taskCounter = 0;

    /** @var (callable(string, string, mixed, string, self): (ElasticsearchResponse|PsrResponse|array<string, mixed>|null))|null */
    private $interceptor;

    public function __construct(
        private SearchEngine $driver = new Elasticsearch,
        private bool $serverless = false,
    ) {}

    /**
     * @param  callable(string, string, mixed, string, self): (ElasticsearchResponse|PsrResponse|array<string, mixed>|null)  $interceptor
     */
    public function intercept(callable $interceptor): self
    {
        $this->interceptor = $interceptor;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $mappings
     * @param  array<string, array<string, mixed>>  $aliases
     */
    public function seedIndex(
        string $name,
        array $aliases = [],
        array $settings = [],
        array $mappings = [],
        int $count = 0,
        ?string $uuid = null,
    ): string {
        $uuid ??= 'uuid-'.(++$this->uuidCounter);
        $indexSettings = $settings['index'] ?? $settings;
        $indexSettings['uuid'] = $uuid;
        $indexSettings['number_of_shards'] ??= '1';
        $indexSettings['number_of_replicas'] ??= '0';

        $this->indices[$name] = [
            'uuid' => $uuid,
            'settings' => ['index' => $indexSettings],
            'mappings' => $mappings === [] ? ['properties' => []] : $mappings,
            'aliases' => $aliases,
            'count' => $count,
        ];

        return $uuid;
    }

    public function __invoke(ElasticsearchRequest $request): ElasticsearchResponse
    {
        $method = $request->getMethod();
        $path = rawurldecode($request->getUri()->getPath());
        $query = $request->getUri()->getQuery();
        $rawBody = (string) $request->getBody();
        $body = $rawBody === '' ? [] : (json_decode($rawBody, true) ?? []);

        $this->requests[] = [
            'method' => $method,
            'path' => $path,
            'query' => $query,
            'body' => $body,
        ];

        if ($this->interceptor !== null) {
            $override = ($this->interceptor)($method, $path, $body, $query, $this);
            if ($override instanceof ElasticsearchResponse) {
                return $override;
            }

            if ($override instanceof PsrResponse) {
                return $this->finalizeResponse($request, $override);
            }

            if (is_array($override)) {
                return $this->finalizeResponse($request, $this->jsonResponse(200, $override));
            }
        }

        return $this->finalizeResponse($request, $this->handle($method, $path, $query, $body));
    }

    public function promise(ElasticsearchRequest $request): Promise
    {
        return new FulfilledPromise($this($request));
    }

    public function driver(): SearchEngine
    {
        return $this->driver;
    }

    public function isServerless(): bool
    {
        return $this->serverless;
    }

    private function finalizeResponse(ElasticsearchRequest $request, PsrResponse $psr): ElasticsearchResponse
    {
        $response = $request->response($psr);
        if ($request->getMethod() === 'HEAD' && $response->code() === 404) {
            return $response;
        }

        if ($response->failed()) {
            throw $response->exception($request);
        }

        return $response;
    }

    private function handle(string $method, string $path, string $query, array $body): PsrResponse
    {
        parse_str($query, $params);

        // /_aliases
        if ($method === 'POST' && $path === '/_aliases') {
            return $this->handleAliases($body['actions'] ?? []);
        }

        // /_alias/{alias}
        if (str_starts_with($path, '/_alias/')) {
            $alias = substr($path, strlen('/_alias/'));
            $matched = $this->indicesForAlias($alias);
            if ($method === 'HEAD') {
                return new PsrResponse($matched === [] ? 404 : 200);
            }

            if ($matched === []) {
                return $this->errorResponse(404, 'alias_not_found_exception', sprintf('alias [%s] missing', $alias));
            }

            $out = [];
            foreach ($matched as $name => $index) {
                $out[$name] = ['aliases' => [$alias => $index['aliases'][$alias] === [] ? new stdClass : $index['aliases'][$alias]]];
            }

            return $this->jsonResponse(200, $out);
        }

        // /_reindex
        if ($method === 'POST' && $path === '/_reindex') {
            return $this->handleReindex($body, $params);
        }

        // /_tasks/{id}/_cancel
        if ($method === 'POST' && preg_match('#^/_tasks/([^/]+)/_cancel$#', $path, $m) === 1) {
            $taskId = $m[1];
            if (! isset($this->tasks[$taskId])) {
                return $this->errorResponse(404, 'resource_not_found_exception', sprintf('task [%s] not found', $taskId));
            }

            $this->tasks[$taskId]['task']['cancelled'] = true;
            $this->cancelledTasks[] = $taskId;

            return $this->jsonResponse(200, ['nodes' => []]);
        }

        // /_tasks/{id}
        if ($method === 'GET' && preg_match('#^/_tasks/([^/]+)$#', $path, $m) === 1) {
            $taskId = $m[1];
            if (! isset($this->tasks[$taskId])) {
                return $this->errorResponse(404, 'resource_not_found_exception', sprintf('task [%s] not found', $taskId));
            }

            return $this->jsonResponse(200, $this->tasks[$taskId]);
        }

        // /{index}/_alias/{alias}
        if (preg_match('#^/([^/]+)/_alias/([^/]+)$#', $path, $m) === 1) {
            [$target, $alias] = [$m[1], $m[2]];
            if ($method === 'HEAD') {
                $exists = isset($this->indices[$target]['aliases'][$alias]);

                return new PsrResponse($exists ? 200 : 404);
            }

            if ($method === 'DELETE') {
                if (! isset($this->indices[$target])) {
                    return $this->errorResponse(404, 'index_not_found_exception', sprintf('no such index [%s]', $target));
                }

                if (! array_key_exists($alias, $this->indices[$target]['aliases'])) {
                    return $this->errorResponse(404, 'aliases_not_found_exception', sprintf('aliases [%s] missing', $alias));
                }

                unset($this->indices[$target]['aliases'][$alias]);

                return $this->jsonResponse(200, ['acknowledged' => true]);
            }

            if ($method === 'PUT') {
                if (! isset($this->indices[$target])) {
                    return $this->errorResponse(404, 'index_not_found_exception', sprintf('no such index [%s]', $target));
                }

                $this->indices[$target]['aliases'][$alias] = $body;

                return $this->jsonResponse(200, ['acknowledged' => true]);
            }
        }

        // /{target}/_block/write
        if ($method === 'PUT' && str_ends_with($path, '/_block/write')) {
            $target = substr($path, 1, -strlen('/_block/write'));
            $resolved = $this->resolveTargets($target);
            if ($resolved === []) {
                return $this->errorResponse(404, 'index_not_found_exception', sprintf('no such index [%s]', $target));
            }

            foreach ($resolved as $name) {
                $this->indices[$name]['settings']['index']['blocks']['write'] = 'true';
            }

            return $this->jsonResponse(200, ['acknowledged' => true, 'shards_acknowledged' => true]);
        }

        // /{target}/_settings
        if (str_ends_with($path, '/_settings')) {
            $target = substr($path, 1, -strlen('/_settings'));
            $resolved = $this->resolveTargets($target);
            if ($resolved === []) {
                return $this->errorResponse(404, 'index_not_found_exception', sprintf('no such index [%s]', $target));
            }

            if ($method === 'GET') {
                $out = [];
                foreach ($resolved as $name) {
                    $out[$name] = ['settings' => $this->indices[$name]['settings']];
                }

                return $this->jsonResponse(200, $out);
            }

            if ($method === 'PUT') {
                foreach ($resolved as $name) {
                    $blocks = $this->indices[$name]['settings']['index']['blocks'] ?? [];
                    $unblockingOnly = array_keys($body) === ['index']
                        && is_array($body['index'])
                        && array_keys($body['index']) === ['blocks.write']
                        && $body['index']['blocks.write'] === false;
                    if (! $unblockingOnly && $this->hasMetadataBlock($blocks)) {
                        return $this->errorResponse(403, 'cluster_block_exception', sprintf('index [%s] blocked by metadata/read_only block', $name));
                    }

                    $this->applySettings($name, $body);
                }

                return $this->jsonResponse(200, ['acknowledged' => true]);
            }
        }

        // /{target}/_mapping
        if (str_ends_with($path, '/_mapping')) {
            $target = substr($path, 1, -strlen('/_mapping'));
            $resolved = $this->resolveTargets($target);
            if ($resolved === []) {
                return $this->errorResponse(404, 'index_not_found_exception', sprintf('no such index [%s]', $target));
            }

            if ($method === 'GET') {
                $out = [];
                foreach ($resolved as $name) {
                    $out[$name] = ['mappings' => $this->indices[$name]['mappings']];
                }

                return $this->jsonResponse(200, $out);
            }

            if ($method === 'PUT') {
                foreach ($resolved as $name) {
                    if (isset($body['_meta'])) {
                        $this->indices[$name]['mappings']['_meta'] = $body['_meta'];
                    }
                }

                return $this->jsonResponse(200, ['acknowledged' => true]);
            }
        }

        // /{target}/_refresh
        if ($method === 'POST' && str_ends_with($path, '/_refresh')) {
            $target = substr($path, 1, -strlen('/_refresh'));
            if ($this->resolveTargets($target) === []) {
                return $this->errorResponse(404, 'index_not_found_exception', sprintf('no such index [%s]', $target));
            }

            return $this->jsonResponse(200, ['_shards' => ['total' => 1, 'successful' => 1, 'failed' => 0]]);
        }

        // /{target}/_count
        if ($method === 'GET' && str_ends_with($path, '/_count')) {
            $target = substr($path, 1, -strlen('/_count'));
            $resolved = $this->resolveTargets($target);
            if ($resolved === []) {
                return $this->errorResponse(404, 'index_not_found_exception', sprintf('no such index [%s]', $target));
            }

            $total = 0;
            foreach ($resolved as $name) {
                $total += $this->indices[$name]['count'];
            }

            return $this->jsonResponse(200, ['count' => $total]);
        }

        // /{target} (index create / get / head / delete)
        $target = ltrim($path, '/');
        if (! str_contains($target, '/')) {
            if ($method === 'HEAD') {
                return new PsrResponse($this->resolveTargets($target) === [] ? 404 : 200);
            }

            if ($method === 'PUT') {
                if (isset($this->indices[$target]) || $this->indicesForAlias($target) !== []) {
                    return $this->errorResponse(400, 'resource_already_exists_exception', sprintf('index [%s] already exists', $target));
                }

                $settings = $body['settings'] ?? [];
                $indexSettings = $settings['index'] ?? $settings;
                if ($this->templateFinalPipeline !== null && ! isset($indexSettings['final_pipeline'])) {
                    $indexSettings['final_pipeline'] = $this->templateFinalPipeline;
                }

                $this->seedIndex(
                    $target,
                    aliases: is_array($body['aliases'] ?? null) ? $body['aliases'] : [],
                    settings: $this->normalizeFlatSettings($indexSettings),
                    mappings: is_array($body['mappings'] ?? null) ? $body['mappings'] : [],
                );

                return $this->jsonResponse(200, ['acknowledged' => true, 'shards_acknowledged' => true, 'index' => $target]);
            }

            if ($method === 'GET') {
                $resolved = $this->resolveTargets($target);
                if ($resolved === []) {
                    if (($params['ignore_unavailable'] ?? null) === 'true') {
                        return $this->jsonResponse(200, []);
                    }

                    return $this->errorResponse(404, 'index_not_found_exception', sprintf('no such index [%s]', $target));
                }

                $out = [];
                foreach ($resolved as $name) {
                    $out[$name] = $this->formatIndex($name);
                }

                return $this->jsonResponse(200, $out);
            }

            if ($method === 'DELETE') {
                if (! isset($this->indices[$target])) {
                    return $this->errorResponse(404, 'index_not_found_exception', sprintf('no such index [%s]', $target));
                }

                unset($this->indices[$target]);
                $this->deleted[] = $target;

                return $this->jsonResponse(200, ['acknowledged' => true]);
            }
        }

        return $this->jsonResponse(200, ['acknowledged' => true]);
    }

    private function handleAliases(array $actions): PsrResponse
    {
        $next = $this->indices;

        foreach ($actions as $action) {
            if (isset($action['remove'])) {
                $index = $action['remove']['index'];
                $alias = $action['remove']['alias'];
                $mustExist = $action['remove']['must_exist'] ?? false;

                if (! isset($next[$index])) {
                    return $this->errorResponse(404, 'index_not_found_exception', sprintf('no such index [%s]', $index));
                }

                if ($this->hasMetadataBlock($next[$index]['settings']['index']['blocks'] ?? [])) {
                    return $this->errorResponse(403, 'cluster_block_exception', sprintf('index [%s] blocked by read_only/metadata block', $index));
                }

                if (! array_key_exists($alias, $next[$index]['aliases'])) {
                    if ($mustExist) {
                        return $this->errorResponse(404, 'aliases_not_found_exception', sprintf('aliases [%s] missing', $alias));
                    }

                    continue;
                }

                unset($next[$index]['aliases'][$alias]);
            } elseif (isset($action['add'])) {
                $spec = $action['add'];
                $index = $spec['index'];
                $alias = $spec['alias'];
                unset($spec['index'], $spec['alias']);

                if (! isset($next[$index])) {
                    return $this->errorResponse(404, 'index_not_found_exception', sprintf('no such index [%s]', $index));
                }

                if ($this->hasMetadataBlock($next[$index]['settings']['index']['blocks'] ?? [])) {
                    return $this->errorResponse(403, 'cluster_block_exception', sprintf('index [%s] blocked by read_only/metadata block', $index));
                }

                if (($spec['is_write_index'] ?? false) === true) {
                    foreach ($next as $otherName => $otherIndex) {
                        if ($otherName !== $index && (($otherIndex['aliases'][$alias]['is_write_index'] ?? false) === true)) {
                            return $this->errorResponse(400, 'illegal_argument_exception', sprintf('alias [%s] has more than one write index', $alias));
                        }
                    }
                }

                $next[$index]['aliases'][$alias] = $spec;
            }
        }

        $this->indices = $next;

        return $this->jsonResponse(200, ['acknowledged' => true]);
    }

    private function handleReindex(array $body, array $params): PsrResponse
    {
        $source = (string) ($body['source']['index'] ?? '');
        $dest = (string) ($body['dest']['index'] ?? '');
        $requireAlias = ($params['require_alias'] ?? null) === 'true';

        $sourceIndices = $this->resolveTargets($source);
        if ($sourceIndices === []) {
            return $this->errorResponse(404, 'index_not_found_exception', sprintf('no such index [%s]', $source));
        }

        $destAliases = $this->indicesForAlias($dest);
        if ($requireAlias) {
            if ($destAliases === []) {
                return $this->errorResponse(400, 'illegal_argument_exception', sprintf('index [%s] is not an alias', $dest));
            }

            $destIndex = $this->writeIndexForAlias($dest, $destAliases);
            if ($destIndex === null) {
                return $this->errorResponse(400, 'illegal_argument_exception', sprintf('no write index for alias [%s]', $dest));
            }
        } elseif ($destAliases !== []) {
            $destIndex = $this->writeIndexForAlias($dest, $destAliases) ?? (string) array_key_first($destAliases);
        } elseif (isset($this->indices[$dest])) {
            $destIndex = $dest;
        } else {
            return $this->errorResponse(400, 'invalid_index_name_exception', sprintf('index [%s] does not exist', $dest));
        }

        $blocks = $this->indices[$destIndex]['settings']['index']['blocks'] ?? [];
        if ($this->isEnabled($blocks['write'] ?? false) || $this->hasMetadataBlock($blocks)) {
            return $this->errorResponse(403, 'cluster_block_exception', sprintf('destination [%s] is blocked', $destIndex));
        }

        $copied = 0;
        foreach ($sourceIndices as $name) {
            $copied += $this->indices[$name]['count'];
        }

        $this->indices[$destIndex]['count'] = $copied;
        $response = [
            'took' => 1,
            'timed_out' => false,
            'total' => $copied,
            'updated' => 0,
            'created' => $copied,
            'deleted' => 0,
            'batches' => 1,
            'version_conflicts' => 0,
            'noops' => 0,
            'failures' => [],
        ];

        if (($params['wait_for_completion'] ?? 'true') === 'false') {
            $taskId = 'node:'.(++$this->taskCounter);
            $this->tasks[$taskId] = [
                'completed' => true,
                'task' => [
                    'node' => 'node',
                    'id' => $this->taskCounter,
                    'action' => 'indices:data/write/reindex',
                    'description' => sprintf('reindex from [%s] to [%s]', $source, $dest),
                    'cancellable' => true,
                    'cancelled' => false,
                ],
                'response' => $response,
            ];

            return $this->jsonResponse(200, ['task' => $taskId]);
        }

        return $this->jsonResponse(200, $response);
    }

    /**
     * @return list<string>
     */
    private function resolveTargets(string $target): array
    {
        $names = [];
        foreach (explode(',', $target) as $part) {
            if (isset($this->indices[$part])) {
                $names[$part] = true;

                continue;
            }

            foreach (array_keys($this->indicesForAlias($part)) as $aliased) {
                $names[$aliased] = true;
            }
        }

        return array_map('strval', array_keys($names));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function indicesForAlias(string $alias): array
    {
        $matched = [];
        foreach ($this->indices as $name => $index) {
            if (array_key_exists($alias, $index['aliases'])) {
                $matched[$name] = $index;
            }
        }

        return $matched;
    }

    private function writeIndexForAlias(string $alias, array $matched): ?string
    {
        if (count($matched) === 1) {
            $name = (string) array_key_first($matched);
            $opts = $matched[$name]['aliases'][$alias] ?? [];

            return ($opts['is_write_index'] ?? true) === false ? null : $name;
        }

        foreach ($matched as $name => $index) {
            if (($index['aliases'][$alias]['is_write_index'] ?? false) === true) {
                return (string) $name;
            }
        }

        return null;
    }

    private function applySettings(string $name, array $body): void
    {
        $flat = $body['index'] ?? $body;
        foreach ($flat as $key => $value) {
            $key = str_starts_with((string) $key, 'index.') ? substr((string) $key, 6) : (string) $key;
            if (str_starts_with($key, 'blocks.')) {
                $block = substr($key, 7);
                $this->indices[$name]['settings']['index']['blocks'][$block] = $value ? 'true' : 'false';
            } else {
                $this->indices[$name]['settings']['index'][$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }
    }

    private function normalizeFlatSettings(array $settings): array
    {
        $normalized = [];
        foreach ($settings as $key => $value) {
            $key = str_starts_with((string) $key, 'index.') ? substr((string) $key, 6) : (string) $key;
            if (str_starts_with($key, 'blocks.')) {
                $normalized['blocks'][substr($key, 7)] = $value ? 'true' : 'false';
            } else {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    private function hasMetadataBlock(array $blocks): bool
    {
        if ($this->isEnabled($blocks['read_only'] ?? false)) {
            return true;
        }

        if ($this->isEnabled($blocks['read_only_allow_delete'] ?? false)) {
            return true;
        }

        return $this->isEnabled($blocks['metadata'] ?? false);
    }

    private function isEnabled(mixed $value): bool
    {
        return in_array($value, [true, 'true'], true);
    }

    private function formatIndex(string $name): array
    {
        $index = $this->indices[$name];
        $aliases = [];
        foreach ($index['aliases'] as $alias => $options) {
            $aliases[$alias] = $options === [] ? new stdClass : $options;
        }

        return [
            'aliases' => $aliases,
            'mappings' => $index['mappings'],
            'settings' => $index['settings'],
        ];
    }

    private function jsonResponse(int $code, array $payload): PsrResponse
    {
        return new PsrResponse($code, ['Content-Type' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function errorResponse(int $code, string $type, string $reason): PsrResponse
    {
        return $this->jsonResponse($code, [
            'error' => [
                'root_cause' => [['type' => $type, 'reason' => $reason]],
                'type' => $type,
                'reason' => $reason,
            ],
            'status' => $code,
        ]);
    }
}
