<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AccessGuard;
use App\Services\Setup\SetupImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * First set-up from the PILI products template (docs/SETUP.md): families, items, prices and their stock. "check" lists every problem and creates
 * nothing; "import" creates everything in one go, only when the file has no problem.
 */
class SetupImportController extends Controller
{
    public function __construct(private readonly SetupImport $import, private readonly AccessGuard $guard) {}

    public function store(Request $request): JsonResponse
    {
        foreach (['menu.manage', 'prices.manage', 'stock.manage'] as $permission) {
            $this->guard->assertPermission($request->user(), $permission);
        }
        $data = $request->validate([
            'file' => ['required', 'file', 'max:1024', 'mimes:csv,txt'],
            'mode' => ['required', Rule::in(['check', 'import'])],
        ]);
        $csv = (string) file_get_contents($data['file']->getRealPath());
        if (! mb_check_encoding($csv, 'UTF-8')) {
            $csv = mb_convert_encoding($csv, 'UTF-8', 'Windows-1252'); // Excel's default "CSV" on Windows
        }

        return response()->json($data['mode'] === 'import' ? $this->import->import($request->user(), $csv) : $this->import->check($csv));
    }
}
