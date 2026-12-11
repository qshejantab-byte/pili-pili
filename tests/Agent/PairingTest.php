<?php

namespace Tests\Agent;

use PHPUnit\Framework\TestCase;
use PiliAgent\Pairing;

/** The agent side of pairing: it trades the code for a key and writes config.json, keeping other settings. */
class PairingTest extends TestCase
{
    private string $config;

    protected function setUp(): void
    {
        $this->config = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pili-pair-'.bin2hex(random_bytes(4)).DIRECTORY_SEPARATOR.'config.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->config);
        @rmdir(dirname($this->config));
    }

    public function test_it_writes_the_key_and_keeps_other_settings(): void
    {
        mkdir(dirname($this->config));
        file_put_contents($this->config, json_encode(['server_url' => 'https://old.example', 'token' => 'old', 'poll_seconds' => 2]));
        $sent = null;
        $name = Pairing::pair('https://pos.example.com/', 'abcd-efgh', $this->config, post: function (string $url, string $json) use (&$sent) {
            $sent = [$url, json_decode($json, true)];

            return [200, json_encode(['name' => 'Bar PC', 'token' => '7|secret'])];
        });

        $this->assertSame('Bar PC', $name);
        $this->assertSame('https://pos.example.com/api/pair', $sent[0]);
        $this->assertSame('abcd-efgh', $sent[1]['code']);
        $this->assertSame(['server_url' => 'https://pos.example.com', 'token' => '7|secret', 'poll_seconds' => 2], json_decode(file_get_contents($this->config), true));
    }

    public function test_a_refused_code_explains_itself_and_changes_nothing(): void
    {
        try {
            Pairing::pair('https://pos.example.com', 'WRNG-CODE', $this->config, post: fn () => [422, json_encode(['errors' => ['code' => ['This pairing code is wrong or has expired.']]])]);
            $this->fail('Expected a refusal');
        } catch (\RuntimeException $e) {
            $this->assertSame('This pairing code is wrong or has expired.', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->config);
    }

    public function test_plain_http_is_refused_except_on_this_pc(): void
    {
        $ok = fn () => [200, json_encode(['name' => 'Test', 'token' => '1|t'])];
        Pairing::pair('http://localhost:8000', 'ABCD-EFGH', $this->config, post: $ok);
        $this->assertSame('http://localhost:8000', json_decode(file_get_contents($this->config), true)['server_url']);

        $this->expectException(\InvalidArgumentException::class);
        Pairing::pair('http://pos.example.com', 'ABCD-EFGH', $this->config, post: $ok);
    }
}
