<?php

declare(strict_types=1);

namespace Ohmyfin\Tests;

use Ohmyfin\Ohmyfin;
use Ohmyfin\OhmyfinException;
use PHPUnit\Framework\TestCase;

/**
 * screen() against a canned answer. PHP's own web server stands in for the API: no test calls ohmyfin.ai.
 */
class ScreenTest extends TestCase
{
    /** @var resource */
    private $server;

    private string $seen;

    private int $port;

    protected function setUp(): void
    {
        $this->seen = (string) tempnam(sys_get_temp_dir(), 'ohmyfin');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $this->server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $this->port, __DIR__ . '/api.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['SEEN' => $this->seen]);
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $this->port); $i++) {
            usleep(20000);
        }
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        unlink($this->seen);
    }

    private function client(string $key = 'test-key'): Ohmyfin
    {
        return new Ohmyfin($key, 'http://127.0.0.1:' . $this->port);
    }

    public function testSendsTheNameAndReturnsTheAnswerWithItsRecord(): void
    {
        $result = $this->client()->screen(['name' => 'Example Trading FZE', 'entity_type' => 'organization', 'address' => 'Dubai, United Arab Emirates', 'identifiers' => ['EXAMPLE-2043118']]);
        $seen = json_decode((string) file_get_contents($this->seen), true);

        $this->assertSame('POST /api/v5/sanctions/screen', $seen['call']);
        $this->assertSame('test-key', $seen['key']);
        $this->assertSame('ohmyfin-php/1.1.0', $seen['agent']);
        $this->assertSame(['name' => 'Example Trading FZE', 'entity_type' => 'organization', 'address' => 'Dubai, United Arab Emirates', 'identifiers' => ['EXAMPLE-2043118']], $seen['body']);
        $this->assertSame('BLOCK', $result['recommended_action']);
        $this->assertSame('OFAC: SDN', $result['matches'][0]['list_name']);
        $this->assertSame(330, $result['lists_as_of']['searched']);
        $this->assertSame('SCR-00000123', $result['report_id']);
    }

    public function testAsksForANameBeforeItCalls(): void
    {
        try {
            $this->client()->screen([]);
            $this->fail('No exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('name is required', $e->getMessage());
        }
        $this->assertSame('', file_get_contents($this->seen));
    }

    public function testRefusesAMisspeltArgumentBeforeItCalls(): void
    {
        try {
            $this->client()->screen(['name' => 'Example Trading FZE', 'treshold' => 0.7]);
            $this->fail('No exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("unexpected argument 'treshold'", $e->getMessage());
        }
        $this->assertSame('', file_get_contents($this->seen));
    }

    public function testARefusedCallCarriesTheApisOwnWords(): void
    {
        $e = $this->refusal($this->client('wrong-key'));
        $this->assertSame([401, 'Invalid API key'], [$e->getStatusCode(), $e->getMessage()]);
    }

    public function testAWrongArgumentCarriesTheApisOwnWords(): void
    {
        $e = $this->refusal($this->client('wrong-argument'));
        $words = 'The threshold may not be greater than 0.95.';
        $this->assertSame([400, $words, ['threshold' => [$words]]], [$e->getStatusCode(), $e->getMessage(), $e->getErrors()]);
    }

    public function testWithoutAnAnswerItIsAnOhmyfinException(): void
    {
        foreach ([$this->client('no-json'), new Ohmyfin('test-key', 'http://127.0.0.1:1')] as $client) {
            $e = $this->refusal($client);
            $this->assertSame(0, $e->getStatusCode());
            $this->assertStringStartsWith('Request failed: ', $e->getMessage());
        }
    }

    private function refusal(Ohmyfin $client): OhmyfinException
    {
        try {
            $client->screen(['name' => 'Example Trading FZE']);
        } catch (OhmyfinException $e) {
            return $e;
        }
        $this->fail('No exception');
    }
}
