<?php

declare(strict_types=1);

namespace Sigmie\AI\APIs;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Sigmie\AI\Contracts\EmbeddingsApi;
use Sigmie\Helpers\ImageHelper;

use function Sigmie\Functions\batch_slots;

class JinaClipApi implements EmbeddingsApi
{
    protected Client $client;

    public function __construct(
        string $baseUrl = 'http://localhost:7996',
        protected string $model = 'ViT-B/32'
    ) {
        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/').'/',
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'timeout' => 120,
        ]);
    }

    /**
     * Generate embeddings for a single text or image
     */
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

    /**
     * Generate embeddings for multiple texts/images in batch.
     * Items may specify `'modality' => 'text'|'image'` to avoid modality inference.
     */
    public function batchEmbed(array $payload): array
    {
        if ($payload === []) {
            return [];
        }

        foreach (batch_slots($payload, null, $this->maxBatchSize()) as $group) {
            $data = [];
            foreach ($group['texts'] as $index => $text) {
                $item = $payload[$group['keys'][$index]] ?? null;
                $modality = is_array($item) && is_string($item['modality'] ?? null) ? $item['modality'] : null;
                $data[] = $this->input($text, $modality);
            }

            $response = $this->client->post('post', [
                RequestOptions::JSON => ['data' => $data, 'execEndpoint' => '/'],
            ]);

            foreach (ApiResponse::jinaEmbeddings($response, count($group['keys'])) as $index => $vector) {
                $payload[$group['keys'][$index]]['vector'] = ApiResponse::resizeEmbedding($vector, $group['dims']);
            }
        }

        return $payload;
    }

    /**
     * Generate embeddings asynchronously
     */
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

    public function model(): string
    {
        return $this->model;
    }

    public function maxBatchSize(): int
    {
        return 2048;
    }

    private function embedWithModality(string $value, int $dimensions, ?string $modality): array
    {
        $response = $this->client->post('post', [
            RequestOptions::JSON => ['data' => [$this->input($value, $modality)], 'execEndpoint' => '/'],
        ]);

        return ApiResponse::resizeEmbedding(ApiResponse::jinaEmbeddings($response, 1)[0], $dimensions);
    }

    private function promiseEmbedWithModality(string $value, int $dimensions, ?string $modality): PromiseInterface
    {
        return $this->client->postAsync('post', [
            RequestOptions::JSON => ['data' => [$this->input($value, $modality)], 'execEndpoint' => '/'],
        ])->then(static function (ResponseInterface $response): ResponseInterface {
            ApiResponse::jinaEmbeddings($response, 1);

            return $response;
        });
    }

    private function input(string $text, ?string $modality = null): array
    {
        if ($modality === 'text') {
            return ['text' => $text];
        }

        if ($modality === 'image') {
            $uri = ImageHelper::base64ImageUri($text) ?? (ImageHelper::isUrl($text) ? $text : null);

            if ($uri === null) {
                throw new InvalidArgumentException('Expected an HTTP(S) image URL, image data URI, or base64-encoded image.');
            }

            return ['uri' => $uri];
        }

        if ($modality !== null) {
            throw new InvalidArgumentException(sprintf("Invalid CLIP modality '%s'. Expected 'text' or 'image'.", $modality));
        }

        $uri = ImageHelper::base64ImageUri($text) ?? (ImageHelper::isUrl($text) ? $text : null);

        return $uri === null ? ['text' => $text] : ['uri' => $uri];
    }
}
