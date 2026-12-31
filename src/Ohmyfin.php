<?php

declare(strict_types=1);

namespace Ohmyfin;

/**
 * Ohmyfin API Client
 *
 * Official PHP SDK for Ohmyfin API - sanctions screening,
 * payment checks, tracking and correspondent banking data.
 *
 * Get your API key at https://ohmyfin.ai/profile/api
 *
 * Ohmyfin is previously known as TrackMySwift.
 *
 * @see https://ohmyfin.ai
 * @license MIT
 *
 * Example:
 * ```php
 * $client = new Ohmyfin('your-api-key');
 * $result = $client->track([
 *     'uetr' => '97ed4827-7b6f-4491-a06f-b548d5a7512d',
 *     'amount' => 10000,
 *     'date' => '2024-01-15',
 *     'currency' => 'USD'
 * ]);
 * echo $result['status'];
 * ```
 */
class Ohmyfin
{
    /**
     * What screen() takes
     */
    private const SCREEN_ARGUMENTS = [
        'name', 'threshold', 'max_results', 'include_lists', 'exclude_lists',
        'entity_type', 'date_of_birth', 'nationality', 'address', 'identifiers',
    ];

    /**
     * API key
     */
    protected string $apiKey;

    /**
     * Base URL for the API
     */
    protected string $baseUrl;

    /**
     * Request timeout in seconds
     */
    protected int $timeout;

    /**
     * Create an Ohmyfin client.
     *
     * @param string $apiKey Your Ohmyfin API key (get one at https://ohmyfin.ai/profile/api)
     * @param string $baseUrl API base URL (default: https://ohmyfin.ai)
     * @param int $timeout Request timeout in seconds (default: 30)
     *
     * @throws \InvalidArgumentException If API key is empty
     */
    public function __construct(
        string $apiKey,
        string $baseUrl = 'https://ohmyfin.ai',
        int $timeout = 30
    ) {
        if (empty($apiKey)) {
            throw new \InvalidArgumentException(
                'API key is required. Get your API key at https://ohmyfin.ai/profile/api'
            );
        }

        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
    }

    /**
     * Make an API request.
     *
     * @param string $method HTTP method
     * @param string $path API endpoint path
     * @param array $data Request data
     * @return array Response data
     *
     * @throws OhmyfinException If the request fails
     */
    protected function request(string $method, string $path, array $data = []): array
    {
        $url = $this->baseUrl . $path;

        $ch = curl_init();

        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => [
                'KEY: ' . $this->apiKey,
                'Content-Type: application/json',
                'Accept: application/json',
                'User-Agent: ohmyfin-php/1.1.0'
            ],
            CURLOPT_CUSTOMREQUEST => $method,
        ]);

        if (!empty($data)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }

        $response = curl_exec($ch);
        $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        curl_close($ch);

        if ($error) {
            throw new OhmyfinException('Request failed: ' . $error, 0);
        }

        $decoded = json_decode($response, true);

        if ($statusCode >= 400) {
            // A wrong argument is answered in `errors`, by argument: ['threshold' => ['...']]
            $errors = (array) ($decoded['errors'] ?? []);
            $words = [];
            array_walk_recursive($errors, function ($text) use (&$words) {
                $words[] = $text;
            });

            throw new OhmyfinException(
                $decoded['message'] ?? $decoded['error'] ?? (implode(' ', $words) ?: 'API request failed'),
                $statusCode,
                $errors
            );
        }

        return $decoded ?? [];
    }

    /**
     * Screen a name against sanctions, watchlist and PEP lists.
     *
     * @param array $params Screening parameters:
     *   - name: string (required) The person or company to screen
     *   - threshold: float (optional) How close a name must be, 0.6 to 0.95 (default: 0.8)
     *   - max_results: int (optional) How many matches to return, 1 to 100 (default: 50)
     *   - include_lists: string[] (optional) Search only these lists, e.g. ['OFAC: SDN']
     *   - exclude_lists: string[] (optional) Leave these lists out (use one of the two)
     *   - entity_type: string (optional) 'person', 'organization' (a company), 'vessel' or 'aircraft'
     *   - date_of_birth: string (optional) Date of birth (YYYY-MM-DD)
     *   - nationality: string (optional) Country in English, e.g. 'Germany'
     *   - address: string (optional) Address in one line, e.g. 'Dubai, United Arab Emirates'
     *   - identifiers: string[] (optional) Company, passport or tax numbers
     *
     * @return array The answer and its record: recommended_action, total_matches, matches,
     *   lists_searched, lists_as_of, screened_at, report_id, report_hash
     *
     * @throws \InvalidArgumentException If name is missing or an argument is unknown
     * @throws OhmyfinException If there is no answer: the call was refused, did not finish or did not connect
     *
     * Example:
     * ```php
     * $result = $client->screen(['name' => 'Example Trading FZE']);
     * echo $result['recommended_action'] . ' ' . $result['report_id'];
     * ```
     */
    public function screen(array $params): array
    {
        if (empty($params['name'])) {
            throw new \InvalidArgumentException('name is required');
        }

        $unknown = array_diff(array_keys($params), self::SCREEN_ARGUMENTS);
        if ($unknown) {
            throw new \InvalidArgumentException(
                "screen() got an unexpected argument '" . reset($unknown) . "'. It takes " . implode(', ', self::SCREEN_ARGUMENTS)
            );
        }

        $answer = $this->request('POST', '/api/v5/sanctions/screen', $params);

        if (!isset($answer['recommended_action'])) {
            throw new OhmyfinException('Request failed: the answer is not a screen', 0);
        }

        return $answer;
    }

    /**
     * Track a SWIFT transaction.
     *
     * @param array $params Tracking parameters:
     *   - uetr: string (optional) UETR (Universal End-to-End Transaction Reference)
     *   - ref: string (optional) Transaction reference (required if uetr not provided)
     *   - amount: float (required) Transaction amount
     *   - date: string (required) Transaction date (YYYY-MM-DD format)
     *   - currency: string (required) Currency code (e.g., 'USD', 'EUR')
     *
     * @return array Transaction tracking result with status, lastupdate, details, limits
     *
     * @throws \InvalidArgumentException If required parameters are missing
     * @throws OhmyfinException If the API request fails
     *
     * Example:
     * ```php
     * $result = $client->track([
     *     'uetr' => '97ed4827-7b6f-4491-a06f-b548d5a7512d',
     *     'amount' => 10000,
     *     'date' => '2024-01-15',
     *     'currency' => 'USD'
     * ]);
     * ```
     */
    public function track(array $params): array
    {
        if (empty($params['uetr']) && empty($params['ref'])) {
            throw new \InvalidArgumentException('Either uetr or ref is required');
        }

        if (empty($params['amount']) || empty($params['date']) || empty($params['currency'])) {
            throw new \InvalidArgumentException('amount, date, and currency are required');
        }

        return $this->request('POST', '/api/track', $params);
    }

    /**
     * Update/report transaction status (for financial institutions).
     *
     * @param array $params Transaction update parameters:
     *   - uetr: string (optional) UETR
     *   - ref: string (optional) Transaction reference
     *   - amount: float (required) Transaction amount
     *   - date: string (required) Transaction date (YYYY-MM-DD)
     *   - currency: string (required) Currency code
     *   - status: string (required) 'in process', 'success', 'rejected', 'on hold'
     *   - role: string (required) 'originator', 'beneficiary', 'intermediary', 'correspondent', 'other'
     *   - swift: string (optional) Your SWIFT/BIC code
     *   - nextName: string (optional) Next bank name in chain
     *   - nextSwift: string (optional) Next bank SWIFT code
     *   - message: string (optional) Additional message
     *   - details: string (optional) Additional details
     *
     * @return array Update confirmation
     *
     * @throws \InvalidArgumentException If required parameters are missing
     * @throws OhmyfinException If the API request fails
     *
     * Example:
     * ```php
     * $client->change([
     *     'uetr' => '97ed4827-7b6f-4491-a06f-b548d5a7512d',
     *     'amount' => 10000,
     *     'date' => '2024-01-15',
     *     'currency' => 'USD',
     *     'status' => 'success',
     *     'role' => 'correspondent'
     * ]);
     * ```
     */
    public function change(array $params): array
    {
        if (empty($params['uetr']) && empty($params['ref'])) {
            throw new \InvalidArgumentException('Either uetr or ref is required');
        }

        if (empty($params['status']) || empty($params['role'])) {
            throw new \InvalidArgumentException('status and role are required');
        }

        return $this->request('POST', '/api/change', $params);
    }

    /**
     * Validate a transaction before sending.
     *
     * @param array $params Validation parameters:
     *   - beneficiary_bic: string (required) Beneficiary bank SWIFT/BIC
     *   - currency: string (required) Currency code
     *   - correspondent_bic: string (optional) Correspondent bank BIC
     *   - correspondent_account: string (optional) Correspondent account
     *   - beneficiary_iban: string (optional) Beneficiary IBAN
     *   - beneficiary_owner: string (optional) Beneficiary name
     *   - beneficiary_country: string (optional) Beneficiary country
     *   - beneficiary_region: string (optional) Beneficiary region
     *   - sender_bic: string (optional) Sender bank BIC
     *   - sender_correspondent_bic: string (optional) Sender correspondent BIC
     *
     * @return array Validation result with status for each field and available_correspondents
     *
     * @throws \InvalidArgumentException If required parameters are missing
     * @throws OhmyfinException If the API request fails
     *
     * Example:
     * ```php
     * $result = $client->validate([
     *     'beneficiary_bic' => 'DEUTDEFF',
     *     'currency' => 'EUR',
     *     'beneficiary_iban' => 'DE89370400440532013000'
     * ]);
     * ```
     */
    public function validate(array $params): array
    {
        if (empty($params['beneficiary_bic']) || empty($params['currency'])) {
            throw new \InvalidArgumentException('beneficiary_bic and currency are required');
        }

        return $this->request('POST', '/api/validate', $params);
    }

    /**
     * Get Standard Settlement Instructions (SSI) for a bank.
     *
     * @param array $params SSI query parameters:
     *   - swift: string (required) Bank SWIFT/BIC code
     *   - currency: string (required) Currency code
     *
     * @return array SSI data with correspondents, currencies, and limits
     *
     * @throws \InvalidArgumentException If required parameters are missing
     * @throws OhmyfinException If the API request fails
     *
     * Example:
     * ```php
     * $ssi = $client->getSSI([
     *     'swift' => 'DEUTDEFF',
     *     'currency' => 'EUR'
     * ]);
     * foreach ($ssi['correspondents'] as $correspondent) {
     *     echo $correspondent['bank'] . ' - ' . $correspondent['swift'] . "\n";
     * }
     * ```
     */
    public function getSSI(array $params): array
    {
        if (empty($params['swift']) || empty($params['currency'])) {
            throw new \InvalidArgumentException('swift and currency are required');
        }

        return $this->request('POST', '/api/getssi', $params);
    }
}
