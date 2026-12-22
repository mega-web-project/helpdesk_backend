<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\AuthorizesDeskRoles;
use App\Http\Controllers\Controller;
use App\Services\XlsxReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Imports the "Device Assets Register" Excel workbook into device_assignments:
 * which worker, site or department was issued which device. Imported rows carry
 * source = 'import'; an import only ever adds, updates or removes those, never
 * issuances made in the app, returned devices, or signed agreements.
 */
class DeviceIssuanceImportController extends Controller
{
    use AuthorizesDeskRoles;

    /** Columns an import compares to decide whether a row changed. */
    private const FIELDS = [
        'device_type', 'employee_name', 'department', 'position', 'location', 'model',
        'serial_number', 'quantity', 'year', 'duration', 'condition', 'employee_id',
    ];

    /** Accepted spreadsheet headers (lower case, single-spaced) for each column. */
    private const HEADERS = [
        'employee_name' => ['name', 'names', 'holder', 'holder name', 'employee', 'employee name', 'staff', 'staff name', 'full name', 'assigned to'],
        'department' => ['department', 'dept'],
        'position' => ['position', 'role', 'job title', 'designation'],
        'location' => ['location', 'warehouse location', 'site', 'branch', 'region'],
        'device_type' => ['device', 'device type', 'type', 'category'],
        'model' => ['model', 'tablet type', 'phone model', 'device model', 'brand', 'make'],
        'serial_number' => ['imei number', 'imei', 'imei no', 'serial', 'serial number', 'serial no', 's/n', 'asset tag', 'tag'],
        'quantity' => ['qty', 'quantity', 'mobile phone', 'count', 'units'],
        'year' => ['year', 'year issued', 'year of issue'],
        'duration' => ['duration', 'age'],
        'condition' => ['condition'],
    ];

    /** Words tidyCase keeps in capitals. */
    private const ACRONYMS = ['IT', 'HR', 'HP', 'NSP', 'BA', 'IVC', 'GM', 'MD', 'CEO', 'CFO', 'PC', 'USA', 'UK'];

    private const MAX_LISTED_CHANGES = 300;

    /**
     * mode=sync  (default) for every device type found in the file, imported rows missing from the file are removed.
     * mode=merge rows are added and updated, nothing is removed.
     * dryRun=1   report what would change without writing anything.
     */
    public function import(Request $request): JsonResponse
    {
        $this->requireIt($request);
        $request->validate([
            'file' => ['required', 'file', 'max:10240', 'extensions:xlsx'],
            'mode' => ['nullable', 'in:sync,merge'],
        ]);
        $mode = $request->input('mode', 'sync');
        $dryRun = $request->boolean('dryRun');

        try {
            $sheets = XlsxReader::read($request->file('file')->getRealPath());
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        [$incoming, $sheetReport, $warnings] = $this->parseWorkbook($sheets);
        abort_if($incoming === [], 422, 'No device rows were found. Each sheet needs a header row with columns such as NAME, MODEL, LOCATION or QTY.');

        $userIds = $this->profileUserIds();
        foreach ($incoming as &$row) {
            $row['employee_id'] = $row['employee_name'] ? ($userIds[$this->norm($row['employee_name'])] ?? null) : null;
        }
        unset($row);

        $plan = $this->plan($incoming, $mode);
        if ($plan['keptSigned'] > 0) {
            $warnings[] = "{$plan['keptSigned']} signed issuance(s) are no longer in the file but were kept, because they carry a signed agreement. Delete them on the page if they are gone.";
        }

        if (! $dryRun) {
            $issuer = $this->userId($request);
            DB::transaction(function () use ($plan, $issuer): void {
                $now = now();
                foreach (array_chunk($plan['create'], 200) as $chunk) {
                    DB::table('device_assignments')->insert(array_map(fn (array $row) => [
                        'id' => (string) Str::uuid(), ...$row, 'source' => 'import', 'status' => 'issued',
                        'issued_by' => $issuer, 'accessories' => json_encode([]), 'created_at' => $now, 'updated_at' => $now,
                    ], $chunk));
                }
                foreach ($plan['update'] as [$id, $row]) {
                    DB::table('device_assignments')->where('id', $id)->update([...$row, 'updated_at' => $now]);
                }
                if ($plan['remove'] !== []) {
                    DB::table('device_assignments')->whereIn('id', $plan['remove'])->delete();
                }
            });
        }

        return response()->json(['success' => true, 'data' => [
            'dryRun' => $dryRun,
            'mode' => $mode,
            'summary' => [
                'rows' => count($incoming),
                'units' => array_sum(array_column($incoming, 'quantity')),
                'created' => count($plan['create']),
                'updated' => $plan['updatedCount'],
                'unchanged' => $plan['unchangedCount'],
                'removed' => count($plan['remove']),
                'linkedToUsers' => count(array_filter(array_column($incoming, 'employee_id'))),
            ],
            'sheets' => $sheetReport,
            'warnings' => $warnings,
            'changes' => $plan['changes'],
        ]]);
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>, 2: array<int, string>}
     */
    private function parseWorkbook(array $sheets): array
    {
        $incoming = [];
        $report = [];
        $warnings = [];

        foreach ($sheets as $sheet) {
            [$headerRow, $columns] = $this->findHeader($sheet['rows']);
            if (! isset($columns['employee_name']) && ! isset($columns['model'])) {
                $report[] = ['sheet' => $sheet['name'], 'deviceType' => null, 'rows' => 0, 'units' => 0, 'skipped' => true,
                    'reason' => 'No device columns found (needs NAME or MODEL)'];

                continue;
            }

            $sheetType = $this->deviceType($sheet['name']);
            $count = 0;
            $units = 0;
            foreach ($sheet['rows'] as $rowNumber => $cells) {
                if ($rowNumber <= $headerRow) {
                    continue;
                }
                $value = fn (string $field) => isset($columns[$field]) ? $this->clean($cells[$columns[$field]] ?? null) : null;
                if (array_filter(array_map($value, array_keys(self::HEADERS))) === []) {
                    continue;
                }

                $row = [
                    'device_type' => ($device = $value('device_type')) ? $this->deviceType($device) : $sheetType,
                    'employee_name' => $value('employee_name'),
                    'department' => $this->tidyCase($value('department')),
                    'position' => $this->tidyCase($value('position')),
                    'location' => $this->tidyCase($value('location')),
                    'model' => $this->tidyCase($value('model')),
                    'serial_number' => $value('serial_number'),
                    'quantity' => $this->quantity($value('quantity')),
                    'year' => $this->year($value('year')),
                    'duration' => $this->duration($value('duration')),
                    'condition' => ($condition = $value('condition')) ? Str::limit(Str::lower($condition), 40, '') : null,
                    'source_sheet' => Str::limit($sheet['name'], 80, ''),
                    'source_row' => $rowNumber,
                ];
                if (! $row['employee_name'] && ! $row['model'] && ! $row['serial_number']) {
                    $warnings[] = "{$sheet['name']} row {$rowNumber}: skipped, it has no name, model or serial number.";

                    continue;
                }
                if ($row['quantity'] === 0) {
                    $warnings[] = "{$sheet['name']} row {$rowNumber}: skipped, quantity is 0.";

                    continue;
                }
                $incoming[] = $row;
                $count++;
                $units += $row['quantity'];
            }
            $report[] = ['sheet' => $sheet['name'], 'deviceType' => $sheetType, 'rows' => $count, 'units' => $units, 'skipped' => false, 'reason' => null];
        }

        return [$incoming, $report, [...$warnings, ...$this->duplicateWarnings($incoming)]];
    }

    /** First row in the top ten that names at least two known columns. */
    private function findHeader(array $rows): array
    {
        foreach (array_slice($rows, 0, 10, true) as $rowNumber => $cells) {
            $columns = [];
            foreach ($cells as $col => $text) {
                $header = rtrim(Str::lower((string) $this->clean($text)), '.:');
                foreach (self::HEADERS as $field => $aliases) {
                    if (! isset($columns[$field]) && in_array($header, $aliases, true)) {
                        $columns[$field] = $col;
                    }
                }
            }
            if (count($columns) >= 2) {
                return [$rowNumber, $columns];
            }
        }

        return [0, []];
    }

    /** Same serial on two devices, or a person listed twice for one device type: likely data-entry slips. */
    private function duplicateWarnings(array $rows): array
    {
        $warnings = [];
        $where = fn (Collection $group) => $group->map(fn ($r) => "{$r['source_sheet']} row {$r['source_row']}")->join(', ');
        $serials = collect($rows)->filter(fn ($r) => $r['serial_number'])->groupBy(fn ($r) => $this->norm($r['serial_number']));
        foreach ($serials as $group) {
            if ($group->count() > 1) {
                $warnings[] = "Serial/IMEI {$group->first()['serial_number']} appears on {$group->count()} devices ({$where($group)}).";
            }
        }
        $people = collect($rows)->filter(fn ($r) => $r['employee_name'])
            ->groupBy(fn ($r) => $r['device_type'].'|'.$this->norm($r['employee_name']));
        foreach ($people as $group) {
            if ($group->count() > 1) {
                $warnings[] = "{$group->first()['employee_name']} is listed {$group->count()} times for {$group->first()['device_type']} ({$where($group)}).";
            }
        }

        return $warnings;
    }

    /**
     * Match incoming rows to earlier imported, not-yet-returned issuances by
     * device type, name and serial (or, without a name, model and location).
     * Rows that share a key are matched in order, so a person listed twice
     * keeps two issuances.
     */
    private function plan(array $incoming, string $mode): array
    {
        $types = array_values(array_unique(array_column($incoming, 'device_type')));
        $existing = DB::table('device_assignments')
            ->where('source', 'import')->where('status', '!=', 'returned')->whereIn('device_type', $types)
            ->orderBy('source_sheet')->orderBy('source_row')->orderBy('created_at')->get()
            ->groupBy(fn (object $row) => $this->identity((array) $row))
            ->map(fn (Collection $group) => $group->values()->all())
            ->all();

        $plan = ['create' => [], 'update' => [], 'remove' => [], 'updatedCount' => 0, 'unchangedCount' => 0, 'keptSigned' => 0, 'changes' => []];
        foreach ($incoming as $row) {
            $key = $this->identity($row);
            $match = isset($existing[$key]) && $existing[$key] !== [] ? array_shift($existing[$key]) : null;
            if (! $match) {
                $plan['create'][] = $row;

                continue;
            }
            // Keep a user link IT set by hand when the name matches no profile.
            $row['employee_id'] ??= $match->employee_id;
            $changed = array_values(array_filter(self::FIELDS, fn (string $field) => (string) ($match->{$field} ?? '') !== (string) ($row[$field] ?? '')));
            $moved = $match->source_sheet !== $row['source_sheet'] || (int) $match->source_row !== $row['source_row'];
            if ($changed !== []) {
                $plan['updatedCount']++;
                $this->noteChange($plan, 'updated', $row, $changed);
            } else {
                $plan['unchangedCount']++;
            }
            if ($changed !== [] || $moved) {
                $plan['update'][] = [$match->id, $row];
            }
        }

        if ($mode === 'sync') {
            foreach ($existing as $leftovers) {
                foreach ($leftovers as $row) {
                    if ($row->signature_path) {
                        $plan['keptSigned']++;

                        continue;
                    }
                    $plan['remove'][] = $row->id;
                    $this->noteChange($plan, 'removed', (array) $row);
                }
            }
        }

        return $plan;
    }

    /** Updates and removals, listed for the preview (additions are only counted). */
    private function noteChange(array &$plan, string $action, array $row, array $fields = []): void
    {
        if (count($plan['changes']) >= self::MAX_LISTED_CHANGES) {
            return;
        }
        $plan['changes'][] = [
            'action' => $action, 'deviceType' => $row['device_type'], 'employeeName' => $row['employee_name'],
            'model' => $row['model'], 'location' => $row['location'], 'sheet' => $row['source_sheet'] ?? null,
            'row' => $row['source_row'] ?? null, 'fields' => $fields,
        ];
    }

    private function identity(array $row): string
    {
        $key = $row['device_type'].'|'.$this->norm($row['employee_name']).'|'.$this->norm($row['serial_number']);

        return $row['employee_name'] ? $key : $key.'|'.$this->norm($row['model']).'|'.$this->norm($row['location']);
    }

    /** Lower-cased full name => user id, for names that belong to exactly one profile. */
    private function profileUserIds(): array
    {
        return DB::table('profiles')->select(['user_id', 'full_name'])->get()
            ->groupBy(fn (object $p) => $this->norm($p->full_name))
            ->filter(fn (Collection $group, string $name) => $name !== '' && $group->count() === 1)
            ->map(fn (Collection $group) => $group->first()->user_id)
            ->all();
    }

    private function deviceType(string $text): string
    {
        $lower = Str::lower($text);

        return match (true) {
            str_contains($lower, 'laptop') || str_contains($lower, 'notebook') => 'Laptop',
            str_contains($lower, 'desktop') || $lower === 'pc' || $lower === 'pcs' => 'Desktop',
            str_contains($lower, 'tablet') => 'Tablet',
            str_contains($lower, 'phone') || str_contains($lower, 'mobile') => 'Phone',
            str_contains($lower, 'printer') => 'Printer',
            str_contains($lower, 'monitor') => 'Monitor',
            default => Str::limit(Str::singular(Str::title($this->clean($text) ?? 'Device')), 60, ''),
        };
    }

    private function clean(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? '');

        return $text === '' ? null : $text;
    }

    private function norm(?string $text): string
    {
        return Str::lower($this->clean($text) ?? '');
    }

    /**
     * ALL-CAPS or all-lower text becomes Title Case so "FINANCE" and "Finance"
     * group together. Acronyms (IT, HR, HP...) and words with a digit or &
     * (R&D, A11) keep their capitals. Mixed-case text is left as typed.
     */
    private function tidyCase(?string $text): ?string
    {
        if ($text === null || ($text !== Str::upper($text) && $text !== Str::lower($text))) {
            return $text;
        }

        return implode(' ', array_map(function (string $word): string {
            $upper = Str::upper($word);
            if (in_array($upper, self::ACRONYMS, true) || preg_match('/[\d&]/', $word)) {
                return $upper;
            }

            return Str::ucfirst(Str::lower($word));
        }, explode(' ', $text)));
    }

    private function quantity(?string $value): int
    {
        if ($value === null || ! is_numeric($value)) {
            return 1;
        }

        return max(0, min(100000, (int) round((float) $value)));
    }

    private function year(?string $value): ?int
    {
        return $value !== null && preg_match('/\b(19|20)\d{2}\b/', $value, $m) ? (int) $m[0] : null;
    }

    /** "1year" -> "1 year"; other text kept. */
    private function duration(?string $value): ?string
    {
        return $value === null ? null : Str::limit(preg_replace('/^(\d+)\s*(years?)$/i', '$1 $2', $value) ?? $value, 60, '');
    }
}
