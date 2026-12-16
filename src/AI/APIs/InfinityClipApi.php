<?php

declare(strict_types=1);

namespace Sigmie\AI\APIs;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use Sigmie\AI\Contracts\EmbeddingsApi;
use Sigmie\Helpers\ImageHelper;

use function Sigmie\Functions\batch_slots;

class InfinityClipApi implements EmbeddingsApi
{
    protected Client $client;

    public function __construct(
        string $baseUrl = 'http://localhost:7996',
        protected string $model = 'wkcn/TinyCLIP-ViT-8M-16-Text-3M-YFCC15M'
    ) {
        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/').'/',
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'timeout' => 120, // Longer timeout for image processing
        ]);
    }

    public function embed(string $text, int $dimensions): array
    {
        return $this->embedWithModality($text, $dimensions, null);
    }

    /**
     * Generate embeddings explicitly as text without sniffing URLs or base64 payloads.
     */
    public function embedText(string $text, int $dimensions): array
    {
        return $this->embedWithModality($text, $dimensions, 'text');
    }

    /**
     * Generate embeddings explicitly as an image (HTTP(S) URL or base64 image).
     */
    public function embedImage(string $image, int $dimensions): array
    {
        return $this->embedWithModality($image, $dimensions, 'image');
    }

    public function batchEmbed(array $payload): array
    {
        foreach (batch_slots($payload, null) as $group) {
            $buckets = [];
            foreach ($group['texts'] as $index => $text) {
                $key = $group['keys'][$index];
                $item = $payload[$key] ?? null;
                $explicitModality = is_array($item) && is_string($item['modality'] ?? null) ? $item['modality'] : null;
                [$modality, $input] = $this->prepareInput($text, $explicitModality);
                $buckets[$modality][$key] = $input;
            }

            foreach ($buckets as $modality => $inputs) {
                $limit = $modality === 'image' ? 32 : $this->maxBatchSize();
                foreach (array_chunk($inputs, $limit, true) as $chunk) {
                    $response = $this->client->post('embeddings', [
                        RequestOptions::JSON => [
                            'model' => $this->model,
                            'input' => array_values($chunk),
                            'modality' => $modality,
                            ...($group['dims'] === null ? [] : ['dimensions' => $group['dims']]),
                        ],
                    ]);
                    $keys = array_keys($chunk);
                    foreach (ApiResponse::embeddings($response, count($keys)) as $index => $vector) {
                        $payload[$keys[$index]]['vector'] = $vector;
                    }
                }
            }
        }

        return $payload;
    }

    public function promiseEmbed(string $text, int $dimensions): PromiseInterface
    {
        return $this->promiseEmbedWithModality($text, $dimensions, null);
    }

    public function promiseEmbedText(string $text, int $dimensions): PromiseInterface
    {
        return $this->promiseEmbedWithModality($text, $dimensions, 'text');
    }

    public function promiseEmbedImage(string $image, int $dimensions): PromiseInterface
    {
        return $this->promiseEmbedWithModality($image, $dimensions, 'image');
    }

    private function embedWithModality(string $value, int $dimensions, ?string $modality): array
    {
        $response = $this->client->post('embeddings', [
            RequestOptions::JSON => $this->singleInput($value, $dimensions, $modality),
        ]);

        return ApiResponse::embeddings($response, 1)[0];
    }

    private function promiseEmbedWithModality(string $value, int $dimensions, ?string $modality): PromiseInterface
    {
        return $this->client->postAsync('embeddings', [
            RequestOptions::JSON => $this->singleInput($value, $dimensions, $modality),
        ]);
    }

    private function singleInput(string $text, int $dimensions, ?string $explicitModality = null): array
    {
        [$modality, $input] = $this->prepareInput($text, $explicitModality);

        return ['model' => $this->model, 'input' => $input, 'modality' => $modality, 'dimensions' => $dimensions];
    }

    private function prepareInput(string $text, ?string $explicitModality = null): array
    {
        if ($explicitModality === 'text') {
            return ['text', $text];
        }

        if ($explicitModality === 'image') {
            if (ImageHelper::isUrl($text)) {
                return ['image', $text];
            }

            $uri = ImageHelper::base64ImageUri($text);
            if ($uri !== null) {
                return ['image', $uri];
            }

            throw new InvalidArgumentException('Expected an HTTP(S) image URL, image data URI, or base64-encoded image.');
        }

        if ($explicitModality !== null) {
            throw new InvalidArgumentException(sprintf("Invalid CLIP modality '%s'. Expected 'text' or 'image'.", $explicitModality));
        }

        if (ImageHelper::isUrl($text)) {
            return ['image', $text];
        }

        $uri = ImageHelper::base64ImageUri($text);
        if ($uri !== null) {
            return ['image', $uri];
        }

        return ['text', $text];
    }

    public function model(): string
    {
        return $this->model;
    }

    public function maxBatchSize(): int
    {
        return 512;
    }
}
