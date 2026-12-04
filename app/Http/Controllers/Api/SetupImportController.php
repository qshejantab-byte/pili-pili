<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AccessGuard;
use App\Services\Setup\SetupImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * First set-up from the PILI CSV templates (Phase 9, docs/SETUP.md). "check" lists every problem and creates
 * nothing; "import" creates everything in one go, only when the file has no problem.
 */
class SetupImportController extends Controller
{
    /** Permissions each kind of file needs (all of them). */
    private const PERMISSIONS = ['menu' => ['menu.manage', 'prices.manage'], 'stock' => ['stock.manage'], 'recipes' => ['stock.recipes']];

    public function __construct(private readonly SetupImport $import, private readonly AccessGuard $guard) {}

    public function store(Request $request, string $kind): JsonResponse
    {
        abort_unless(isset(self::PERMISSIONS[$kind]), 404);
        foreach (self::PERMISSIONS[$kind] as $permission) {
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

        return response()->json($data['mode'] === 'import' ? $this->import->import($request->user(), $kind, $csv) : $this->import->check($kind, $csv));
    }
}
