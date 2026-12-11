<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ManagesRecords;
use App\Http\Controllers\Controller;
use App\Models\Printer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PrinterController extends Controller
{
    use ManagesRecords;

    private const RELATIONS = ['fallback:id,name', 'departments:id,name,printer_id', 'agent:id,name'];

    public function index(): JsonResponse
    {
        $printers = Printer::query()
            ->with(self::RELATIONS)
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $printers->map(fn (Printer $p) => self::present($p))]);
    }

    /** @return array<string, mixed> */
    private static function present(Printer $printer): array
    {
        return [...$printer->toArray(), 'location' => $printer->location()];
    }

    public function store(Request $request): JsonResponse
    {
        $printer = $this->createRecord(Printer::class, $this->validated($request));

        return response()->json(self::present($printer->load(self::RELATIONS)), 201);
    }

    public function update(Request $request, Printer $printer): JsonResponse
    {
        $printer = $this->updateRecord($printer, $this->validated($request, $printer));

        return response()->json(self::present($printer->load(self::RELATIONS)));
    }

    public function destroy(Printer $printer): JsonResponse
    {
        return $this->deleteRecord($printer);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Printer $printer = null): array
    {
        $required = $printer ? 'sometimes' : 'required';
        $transport = (string) $request->input('transport', $printer->transport ?? 'network');
        $changed = $printer === null || $transport !== $printer->transport;
        $port = (int) $request->input('port', $printer->port ?? 9100);
        $agentId = $request->input('agent_id', $printer?->agent_id);
        // Changing how a printer is reached needs its new address; otherwise the old one is kept.
        $needs = fn (bool $applies) => $applies ? ($changed ? 'required' : 'sometimes') : 'exclude';

        $data = $request->validate([
            'name' => [$required, 'string', 'max:60', Rule::unique('printers', 'name')->ignore($printer?->id)],
            'transport' => ['sometimes', Rule::in(Printer::TRANSPORTS)],
            'ip' => [
                $needs($transport === 'network'), 'ip',
                Rule::unique('printers', 'ip')->where('port', $port)->ignore($printer?->id),
            ],
            'port' => [$transport === 'network' ? 'sometimes' : 'exclude', 'integer', 'between:1,65535'],
            'address' => [
                $needs(in_array($transport, Printer::LOCAL_TRANSPORTS, true)), 'string', 'max:120',
                ...($transport === 'usb_spooler' ? ['regex:/^[^\x00-\x1F"]+$/u'] : ['regex:/^COM[1-9][0-9]{0,2}$/i']),
                Rule::unique('printers', 'address')->where('agent_id', $agentId)->ignore($printer?->id),
            ],
            'baud_rate' => [in_array($transport, ['usb_serial', 'bluetooth_serial'], true) ? 'sometimes' : 'exclude', 'nullable', 'integer', Rule::in(Printer::BAUD_RATES)],
            'agent_id' => [
                in_array($transport, Printer::LOCAL_TRANSPORTS, true) ? ($changed || $printer?->agent_id === null ? 'required' : 'sometimes') : ($transport === 'network' ? 'sometimes' : 'exclude'),
                'nullable', 'integer', Rule::exists('agents', 'id')->whereNull('revoked_at'),
            ],
            'paper_mm' => [$required, 'integer', Rule::in(array_keys(Printer::PAPER_SIZES))],
            'codepage' => ['sometimes', Rule::in(Printer::CODEPAGES)],
            'is_cashier' => ['sometimes', 'boolean'],
            'fallback_printer_id' => [
                'sometimes', 'nullable', 'integer', Rule::exists('printers', 'id'),
                ...($printer ? [Rule::notIn([$printer->id])] : []),
            ],
            'active' => ['sometimes', 'boolean'],
        ], [
            'ip.unique' => __('pos.validation.printer_address_taken'),
            'address.unique' => __('pos.validation.printer_device_taken'),
            'address.regex' => __($transport === 'usb_spooler' ? 'pos.validation.printer_name_format' : 'pos.validation.com_port_format'),
            'agent_id.required' => __('pos.validation.printer_needs_agent'),
            'fallback_printer_id.not_in' => __('pos.validation.fallback_self'),
        ]);

        if ($changed) {
            // Only what this kind of connection uses is kept (the rules above exclude the other fields).
            $data['transport'] = $transport;
            $data += ['ip' => null, 'address' => null, 'baud_rate' => null, 'agent_id' => null];
        }
        if (isset($data['address']) && $transport !== 'usb_spooler') {
            $data['address'] = strtoupper($data['address']);
        }

        return $data;
    }
}
