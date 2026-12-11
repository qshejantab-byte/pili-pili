<?php

namespace Tests\Agent;

use PHPUnit\Framework\TestCase;
use PiliAgent\Discovery\DeviceDiscovery;

/** Finding the printers on the print-service PC. A small PHP script stands in for list-devices.ps1. */
class DeviceDiscoveryTest extends TestCase
{
    private string $script;

    protected function setUp(): void
    {
        $this->script = tempnam(sys_get_temp_dir(), 'pili-disc');
    }

    protected function tearDown(): void
    {
        @unlink($this->script);
    }

    private function discovery(string $output, float $timeout = 10.0): DeviceDiscovery
    {
        file_put_contents($this->script, '<?php '.$output);

        return new DeviceDiscovery(everySeconds: 3600, timeout: $timeout, command: fn () => [PHP_BINARY, $this->script]);
    }

    private function finish(DeviceDiscovery $d): void
    {
        $d->tick();
        $d->wait();
    }

    public function test_lists_installed_printers_and_com_ports(): void
    {
        $d = $this->discovery(<<<'PHP'
            echo json_encode(['printers' => [['name' => 'POS58 Printer', 'driver' => 'POS58ENG', 'port' => 'USB001', 'via' => 'usb', 'status' => 'Normal', 'extra' => 'x']],
                'ports' => [['port' => 'COM7', 'via' => 'bluetooth', 'name' => 'MPT-II', 'address' => '86677AA43054']]]);
            PHP);
        $this->assertNull($d->report(), 'nothing to report before the first look-up');
        $this->finish($d);

        $report = $d->report();
        $this->assertSame([['name' => 'POS58 Printer', 'driver' => 'POS58ENG', 'port' => 'USB001', 'via' => 'usb', 'status' => 'Normal']], $report['printers']);
        $this->assertSame('COM7', $report['ports'][0]['port']);
        $this->assertNotEmpty($report['found_at']);
        $this->assertArrayNotHasKey('answer', $report, 'a periodic look-up answers no request');
    }

    public function test_a_single_printer_given_as_an_object_still_makes_a_list(): void
    {
        $d = $this->discovery('echo json_encode(["printers" => ["name" => "XP-80C", "via" => "usb"], "ports" => []]);');
        $this->finish($d);

        $this->assertSame('XP-80C', $d->report()['printers'][0]['name']);
    }

    public function test_a_requested_look_up_is_answered_once(): void
    {
        $d = $this->discovery('echo json_encode(["printers" => [], "ports" => []]);');
        $this->finish($d);
        $d->requestNow();

        $d->tick(); // starts
        $done = false;
        for ($i = 0; $i < 100 && ! $done; $i++) {
            usleep(50_000);
            $done = $d->tick();
        }
        $this->assertTrue($done, 'tick() says when a requested look-up finished, so the agent sends it straight away');
        $this->assertTrue($d->report()['answer']);
        $this->assertArrayNotHasKey('answer', $d->report());
    }

    public function test_a_broken_or_hanging_look_up_keeps_the_last_good_list(): void
    {
        $d = $this->discovery('echo json_encode(["printers" => [["name" => "POS58"]], "ports" => []]);');
        $this->finish($d);

        file_put_contents($this->script, '<?php echo "not json";');
        $d->requestNow();
        $this->finish($d);
        $this->assertSame('POS58', $d->report()['printers'][0]['name']);

        $hanging = $this->discovery('sleep(30);', timeout: 0.5);
        $started = microtime(true);
        $this->finish($hanging);
        $this->assertLessThan(10, microtime(true) - $started, 'a hanging look-up is stopped');
        $this->assertNull($hanging->report());
    }
}
