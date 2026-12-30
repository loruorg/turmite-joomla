<?php

/**
 * @package    Turmite
 * @copyright  (C) 2026 Turmite <https://turmite.com>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Turmite\Joomla;

\defined('_JEXEC') or die;

use Joomla\Http\Http;
use Joomla\Http\HttpFactory;

/**
 * Client for the merchant API of a Turmite server.
 */
final class Api
{
    private const TIMEOUT = 20;

    private readonly Http $http;

    public function __construct(private readonly string $url, private readonly string $apiKey, ?Http $http = null)
    {
        $this->http = $http ?? (new HttpFactory())->getHttp(['follow_location' => false]);
    }

    /**
     * POST /v1/invoice.
     *
     * @param array<string, string> $fields
     *
     * @return array{id: string, url: string, expires: int}
     *
     * @throws ApiException when the request fails or the answer is not an invoice
     */
    public function createInvoice(array $fields): array
    {
        $invoice = $this->post('/v1/invoice', $fields);
        $id      = $invoice['id'] ?? null;
        $url     = $invoice['invoice_url'] ?? null;
        $end     = $invoice['expiration_estimate_date'] ?? null;

        if (
            !(\is_string($id) || \is_int($id)) || preg_match('/^\d{1,20}$/D', (string) $id) !== 1
            || !\is_string($url) || \strlen($url) > 1024 || preg_match('~^https?://~i', $url) !== 1
        ) {
            throw new ApiException('The answer has no invoice ID or invoice URL.');
        }

        return ['id' => (string) $id, 'url' => $url, 'expires' => (\is_string($end) ? strtotime($end) : false) ?: time() + 3600];
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array<string, mixed>
     */
    private function post(string $path, array $fields): array
    {
        if ($this->url === '' || $this->apiKey === '') {
            throw new ApiException('The Turmite URL or the API key is not set in the payment method.');
        }

        try {
            $response = $this->http->post(
                $this->url . $path,
                json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ['x-api-key' => $this->apiKey, 'Content-Type' => 'application/json', 'Accept' => 'application/json'],
                self::TIMEOUT
            );
        } catch (\RuntimeException $e) {
            throw new ApiException('The server did not answer: ' . $e->getMessage());
        }

        $status = $response->getStatusCode();
        $data   = json_decode((string) $response->getBody(), true);

        if ($status < 200 || $status >= 300) {
            $text = static fn (string $key): string => \is_string($data[$key] ?? null) ? $data[$key] : '';

            throw new ApiException($text('message') ?: 'The server answered with an error.', $status, $text('code'));
        }

        if (!\is_array($data)) {
            throw new ApiException('The answer is not JSON.', $status);
        }

        return $data;
    }
}
