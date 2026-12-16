<?php

declare(strict_types=1);

namespace Sigmie\AI;

use Psr\Http\Client\ClientExceptionInterface;
use Sigmie\Base\ElasticsearchException;
use Sigmie\SigmieIndex;
use Throwable;

/**
 * Guards the agent-facing handle() of a tool so any failure — a filter/sort parse error, an
 * unknown field, a query error — is returned to the model as a readable JSON {"error": ...}
 * it can self-correct from, instead of throwing and aborting the whole agent turn.
 *
 * Only handle() is guarded. The structured result() methods still throw, so programmatic
 * callers keep normal exception semantics.
 */
trait HandlesToolErrors
{
    /**
     * @param  callable(): string  $work
     */
    protected function guard(callable $work): string
    {
        try {
            return $work();
        } catch (MalformedBaseFilter $malformedBaseFilter) {
            throw $malformedBaseFilter;
        } catch (Throwable $throwable) {
            return json_encode(
                ['error' => $this->toolErrorMessage($throwable)],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
            );
        }
    }

    protected function hasRestrictedAccess(): bool
    {
        if (isset($this->baseFilters) && is_string($this->baseFilters) && trim($this->baseFilters) !== '') {
            return true;
        }

        return isset($this->index)
            && $this->index instanceof SigmieIndex
            && $this->index->exceptFromTools() !== [];
    }

    protected function toolErrorMessage(Throwable $e): string
    {
        $reason = trim($e->getMessage());
        $restricted = $this->hasRestrictedAccess();

        // Elasticsearch errors often arrive as a JSON body — surface the human-readable reason.
        $decoded = json_decode($reason, true);

        if (is_array($decoded)) {
            if (($decoded['json']['timed_out'] ?? $decoded['timed_out'] ?? false) === true) {
                return 'Elasticsearch timed out before completing the search.';
            }

            $cluster = $decoded['json']['error'] ?? $decoded['error'] ?? null;

            if ($restricted && ($e instanceof ElasticsearchException || $e instanceof ClientExceptionInterface || $cluster !== null)) {
                $reason = 'Elasticsearch could not complete the search.';
            } else {
                $surfaced = is_array($cluster) ? ($cluster['root_cause'][0]['reason'] ?? $cluster['reason'] ?? null) : $cluster;

                if (is_string($surfaced) && $surfaced !== '') {
                    // A parse error quotes the request body, which holds the base filter.
                    $reason = (string) preg_replace('/\s*at \[Source: .*\z/s', '', $surfaced);
                } elseif ($e instanceof ElasticsearchException) {
                    $reason = 'Elasticsearch could not complete the search.';
                }
            }
        } elseif ($restricted && ($e instanceof ElasticsearchException || $e instanceof ClientExceptionInterface)) {
            $reason = 'Elasticsearch could not complete the search.';
        }

        return $reason." Check the field names and the filter/sort syntax in this tool's description, then try again.";
    }
}
