<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\AuthorizesDeskRoles;
use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OperationsController extends Controller
{
    use AuthorizesDeskRoles;

    public function assets(Request $request): JsonResponse
    {
        $query = DB::table('assets')->orderBy('asset_tag');
        if (! $this->isIt($request)) {
            $query->where('assigned_to', $this->userId($request));
        }

        return response()->json(['success' => true, 'data' => $query->get()]);
    }

    public function saveAsset(Request $request, ?string $asset = null): JsonResponse
    {
        $this->requireIt($request);
        $data = $request->validate([
            'assetTag' => ['required', 'string', 'min:2', 'max:40'], 'name' => ['required', 'string', 'min:2', 'max:120'],
            'assetType' => ['required', 'string', 'max:60'], 'manufacturer' => ['nullable', 'string', 'max:60'],
            'model' => ['nullable', 'string', 'max:80'], 'serialNumber' => ['nullable', 'string', 'max:80'],
            'status' => ['required', 'in:in_stock,assigned,in_repair,retired,lost'], 'condition' => ['required', 'in:new,good,fair,poor'],
            'assignedTo' => ['nullable', 'uuid', 'exists:users,id'], 'departmentId' => ['nullable', 'uuid', 'exists:departments,id'],
            'location' => ['nullable', 'string', 'max:120'], 'supplier' => ['nullable', 'string', 'max:80'],
            'purchaseDate' => ['nullable', 'date'], 'warrantyExpiry' => ['nullable', 'date'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:10000000'], 'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $id = $asset ?: (string) Str::uuid();
        $row = ['asset_tag' => strtoupper($data['assetTag']), 'name' => $data['name'], 'asset_type' => $data['assetType'],
            'manufacturer' => $data['manufacturer'] ?? null, 'model' => $data['model'] ?? null, 'serial_number' => $data['serialNumber'] ?? null,
            'status' => $data['status'], 'condition' => $data['condition'], 'assigned_to' => $data['assignedTo'] ?? null,
            'department_id' => $data['departmentId'] ?? null, 'location' => $data['location'] ?? null, 'supplier' => $data['supplier'] ?? null,
            'purchase_date' => $data['purchaseDate'] ?? null, 'warranty_expiry' => $data['warrantyExpiry'] ?? null,
            'cost' => $data['cost'] ?? null, 'notes' => $data['notes'] ?? null, 'updated_at' => now()];
        if ($asset) {
            DB::table('assets')->where('id', $id)->update($row);
        } else {
            DB::table('assets')->insert(['id' => $id, ...$row, 'created_at' => now()]);
        }

        return response()->json(['success' => true, 'data' => ['ok' => true, 'id' => $id]], $asset ? 200 : 201);
    }

    public function deleteAsset(Request $request, string $asset): JsonResponse
    {
        $this->requireIt($request);
        DB::table('assets')->where('id', $asset)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function assignments(Request $request): JsonResponse
    {
        // Dated (app) issuances newest first, then imported register rows in workbook order.
        $query = DB::table('device_assignments')->orderByRaw('issue_date IS NULL')->orderByDesc('issue_date')
            ->orderBy('source_sheet')->orderBy('source_row');
        if (! $this->isIt($request)) {
            $query->where('employee_id', $this->userId($request));
        }
        $rows = $query->get();
        $assets = DB::table('assets')->whereIn('id', $rows->pluck('asset_id')->filter())->get()->keyBy('id');
        $items = DB::table('inventory_items')->whereIn('id', $rows->pluck('inventory_item_id')->filter())->get()->keyBy('id');
        $rows->each(function (object $row) use ($assets, $items): void {
            $row->accessories = $row->accessories ? json_decode($row->accessories, true) : [];
            $row->asset = $row->asset_id ? $assets->get($row->asset_id) : null;
            $row->item = $row->inventory_item_id ? $items->get($row->inventory_item_id) : null;
            $row->signature_url = $row->signature_path ? $this->storageUrl($row->signature_path) : null;
        });

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function saveAssignment(Request $request, ?string $assignment = null): JsonResponse
    {
        $this->requireIt($request);
        $data = $request->validate([
            'assetId' => ['nullable', 'uuid', 'exists:assets,id'], 'inventoryItemId' => ['nullable', 'uuid', 'exists:inventory_items,id'],
            'serialNumber' => ['nullable', 'string', 'max:120'], 'employeeId' => ['nullable', 'uuid', 'exists:users,id', 'required_without:employeeName'],
            'employeeName' => ['nullable', 'string', 'max:160'], 'department' => ['nullable', 'string', 'max:120'],
            'position' => ['nullable', 'string', 'max:120'], 'deviceType' => ['nullable', 'string', 'max:60'],
            'model' => ['nullable', 'string', 'max:120'], 'quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'year' => ['nullable', 'integer', 'min:1990', 'max:2100'], 'duration' => ['nullable', 'string', 'max:60'],
            'issueDate' => ['nullable', 'date', 'required_without:year'], 'expectedReturnDate' => ['nullable', 'date'],
            'condition' => ['nullable', 'in:excellent,new,good,fair,poor'], 'conditionNotes' => ['nullable', 'string', 'max:1000'],
            'accessories' => ['array', 'max:30'], 'accessories.*' => ['string', 'max:80'],
            'location' => ['nullable', 'string', 'max:120'], 'status' => ['required', 'in:issued,acknowledged,returned'],
            'returnPassword' => ['nullable', 'string', 'max:200'], 'returnNotes' => ['nullable', 'string', 'max:1000'],
        ]);
        abort_if(empty($data['assetId']) && empty($data['inventoryItemId']) && empty($data['deviceType']), 422, 'Choose an asset, an inventory item or a device type');
        $id = $assignment ?: (string) Str::uuid();
        $previous = $assignment ? DB::table('device_assignments')->where('id', $assignment)->first() : null;
        $isReturned = $data['status'] === 'returned';
        $row = ['asset_id' => $data['assetId'] ?? null, 'inventory_item_id' => $data['inventoryItemId'] ?? null,
            'serial_number' => $data['serialNumber'] ?? null, 'employee_id' => $data['employeeId'] ?? null,
            'employee_name' => $data['employeeName'] ?? null, 'department' => $data['department'] ?? null, 'position' => $data['position'] ?? null,
            'device_type' => $data['deviceType'] ?? null, 'model' => $data['model'] ?? null, 'quantity' => $data['quantity'] ?? 1,
            'year' => $data['year'] ?? null, 'duration' => $data['duration'] ?? null, 'issued_by' => $this->userId($request),
            'issue_date' => $data['issueDate'] ?? null, 'expected_return_date' => $data['expectedReturnDate'] ?? null, 'condition' => $data['condition'] ?? null,
            'condition_notes' => $data['conditionNotes'] ?? null, 'accessories' => json_encode($data['accessories'] ?? []),
            'location' => $data['location'] ?? null, 'status' => $data['status'], 'returned_at' => $isReturned ? now() : null,
            'returned_by' => $isReturned ? $this->userId($request) : null, 'return_password' => $isReturned ? ($data['returnPassword'] ?? null) : null,
            'return_notes' => $isReturned ? ($data['returnNotes'] ?? null) : null, 'updated_at' => now()];
        DB::transaction(function () use ($assignment, $id, $row, $previous, $data, $isReturned): void {
            if ($assignment) {
                DB::table('device_assignments')->where('id', $id)->update($row);
            } else {
                DB::table('device_assignments')->insert(['id' => $id, ...$row, 'created_at' => now()]);
            }
            if (! empty($data['assetId'])) {
                // assets.condition only knows new/good/fair/poor.
                $assetCondition = match ($data['condition'] ?? null) {
                    'excellent' => 'new', null => 'good', default => $data['condition'],
                };
                DB::table('assets')->where('id', $data['assetId'])->update($isReturned
                    ? ['status' => 'in_stock', 'assigned_to' => null, 'condition' => $assetCondition, 'updated_at' => now()]
                    : ['status' => 'assigned', 'assigned_to' => $data['employeeId'] ?? null, 'condition' => $assetCondition, 'location' => $data['location'] ?? null, 'updated_at' => now()]);
            }
            $oldItem = $previous?->inventory_item_id;
            $newItem = $data['inventoryItemId'] ?? null;
            if ($oldItem && $oldItem !== $newItem && $previous->status !== 'returned') {
                $this->adjustStock($oldItem, 1);
            }
            if ($newItem && (! $previous || $oldItem !== $newItem) && ! $isReturned) {
                $this->adjustStock($newItem, -1);
            } elseif ($newItem && $previous && $oldItem === $newItem) {
                if ($previous->status === 'returned' && ! $isReturned) {
                    $this->adjustStock($newItem, -1);
                }
                if ($previous->status !== 'returned' && $isReturned) {
                    $this->adjustStock($newItem, 1);
                }
            }
        });
        if (! empty($data['employeeId'])) {
            Notification::query()->create(['user_id' => $data['employeeId'], 'title' => $isReturned ? 'Device return recorded' : 'Device issued - signature required',
                'body' => $isReturned ? 'IT has recorded the return of your issued device.' : 'A device has been issued to you. Please review and sign the Device Issuance Agreement.']);
        }

        return response()->json(['success' => true, 'data' => ['ok' => true, 'id' => $id]], $assignment ? 200 : 201);
    }

    public function signAssignment(Request $request, string $assignment): JsonResponse
    {
        $row = DB::table('device_assignments')->where('id', $assignment)->first();
        abort_unless($row && ($row->employee_id === $this->userId($request) || $this->isIt($request)), 403);
        $data = $request->validate(['signedName' => ['required', 'string', 'min:2', 'max:120'], 'signature' => ['required', 'image', 'max:5120']]);
        $path = $request->file('signature')->store('device-signatures/'.$assignment);
        if ($row->signature_path) {
            Storage::delete($row->signature_path);
        }
        DB::table('device_assignments')->where('id', $assignment)->update(['signature_path' => $path, 'signed_name' => $data['signedName'],
            'signed_at' => now(), 'status' => 'acknowledged', 'updated_at' => now()]);

        return response()->json(['success' => true, 'data' => ['ok' => true, 'signature_url' => $this->storageUrl($path)]]);
    }

    public function assignmentSignature(Request $request, string $assignment): StreamedResponse
    {
        $row = DB::table('device_assignments')->where('id', $assignment)->first();
        abort_unless($row && ($row->employee_id === $this->userId($request) || $this->isIt($request)), 403);
        abort_unless($row->signature_path && Storage::exists($row->signature_path), 404);

        return Storage::download($row->signature_path);
    }

    public function returnAssignment(Request $request, string $assignment): JsonResponse
    {
        $data = $request->validate(['condition' => ['required', 'in:new,good,fair,poor'], 'notes' => ['nullable', 'string', 'max:1000']]);
        $row = DB::table('device_assignments')->where('id', $assignment)->first();
        abort_unless($row && $row->employee_id === $this->userId($request), 403, 'You can only return your own device');
        abort_if($row->status === 'returned', 422, 'This device has already been returned');
        DB::transaction(function () use ($row, $data): void {
            DB::table('device_assignments')->where('id', $row->id)->update(['status' => 'returned', 'returned_at' => now(), 'condition' => $data['condition'],
                'condition_notes' => trim(($row->condition_notes ? $row->condition_notes."\n" : '').'Returned by employee: '.($data['notes'] ?? '')), 'updated_at' => now()]);
            if ($row->asset_id) {
                DB::table('assets')->where('id', $row->asset_id)->update(['status' => 'in_stock', 'assigned_to' => null, 'condition' => $data['condition'], 'updated_at' => now()]);
            }
            if ($row->inventory_item_id) {
                $this->adjustStock($row->inventory_item_id, 1);
            }
        });
        $recipients = UserRole::query()->whereIn('role', ['it_staff', 'it_manager', 'admin'])->pluck('user_id')->unique();
        foreach ($recipients as $userId) {
            Notification::query()->create(['user_id' => $userId, 'title' => 'Device returned by employee', 'body' => 'A device was marked as returned (condition: '.$data['condition'].').']);
        }

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function deleteAssignment(Request $request, string $assignment): JsonResponse
    {
        $this->requireIt($request);
        $row = DB::table('device_assignments')->where('id', $assignment)->first();
        if ($row?->signature_path) {
            Storage::delete($row->signature_path);
        }
        DB::table('device_assignments')->where('id', $assignment)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function vaultItems(Request $request): JsonResponse
    {
        $this->requireIt($request);
        $rows = DB::table('vault_items')->select([
            'id', 'name', 'category', 'platform', 'environment', 'url', 'docs_url', 'username',
            'notes', 'doc_content', 'tags', 'owner_id', 'created_by', 'updated_by',
            'last_rotated_at', 'expires_at', 'created_at', 'updated_at',
        ])->orderBy('name')->get();
        $rows->each(fn (object $row) => $row->tags = $row->tags ? json_decode($row->tags, true) : []);

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function revealVaultItem(Request $request, string $vaultItem): JsonResponse
    {
        $this->requireIt($request);

        return response()->json(['success' => true, 'data' => [
            'secret' => (string) (DB::table('vault_items')->where('id', $vaultItem)->value('secret_value') ?? ''),
        ]]);
    }

    public function saveVaultItem(Request $request, ?string $vaultItem = null): JsonResponse
    {
        $this->requireIt($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:140'], 'category' => ['required', 'in:api_integration,api_documentation,credential'],
            'platform' => ['nullable', 'string', 'max:120'], 'environment' => ['required', 'in:production,staging,development,other'],
            'url' => ['nullable', 'string', 'max:500'], 'docsUrl' => ['nullable', 'string', 'max:500'],
            'username' => ['nullable', 'string', 'max:200'], 'secretValue' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:4000'], 'docContent' => ['nullable', 'string', 'max:100000'],
            'tags' => ['array', 'max:20'], 'tags.*' => ['string', 'max:40'], 'ownerId' => ['nullable', 'uuid', 'exists:users,id'],
            'lastRotatedAt' => ['nullable', 'date'], 'expiresAt' => ['nullable', 'date'],
        ]);
        $id = $vaultItem ?: (string) Str::uuid();
        $row = ['name' => $data['name'], 'category' => $data['category'], 'platform' => $data['platform'] ?? null,
            'environment' => $data['environment'], 'url' => $data['url'] ?? null, 'docs_url' => $data['docsUrl'] ?? null,
            'username' => $data['username'] ?? null, 'notes' => $data['notes'] ?? null, 'doc_content' => $data['docContent'] ?? '',
            'tags' => json_encode($data['tags'] ?? []), 'owner_id' => $data['ownerId'] ?? null,
            'last_rotated_at' => $data['lastRotatedAt'] ?? null, 'expires_at' => $data['expiresAt'] ?? null,
            'updated_by' => $this->userId($request), 'updated_at' => now()];
        if (! empty($data['secretValue'])) {
            $row['secret_value'] = $data['secretValue'];
        }
        if ($vaultItem) {
            DB::table('vault_items')->where('id', $id)->update($row);
        } else {
            DB::table('vault_items')->insert(['id' => $id, ...$row, 'secret_value' => $data['secretValue'] ?? null,
                'created_by' => $this->userId($request), 'created_at' => now()]);
        }

        return response()->json(['success' => true, 'data' => ['ok' => true, 'id' => $id]], $vaultItem ? 200 : 201);
    }

    public function deleteVaultItem(Request $request, string $vaultItem): JsonResponse
    {
        $this->requireIt($request);
        DB::table('vault_items')->where('id', $vaultItem)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function inventory(Request $request): JsonResponse
    {
        $this->requireIt($request);

        return response()->json(['success' => true, 'data' => [
            'items' => DB::table('inventory_items')->orderBy('name')->get(),
            'categories' => DB::table('inventory_categories')->orderBy('name')->get(),
        ]]);
    }

    public function saveInventoryItem(Request $request, ?string $inventoryItem = null): JsonResponse
    {
        $this->requireIt($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:140'], 'sku' => ['nullable', 'string', 'max:60'],
            'categoryId' => ['nullable', 'uuid', 'exists:inventory_categories,id'], 'quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'unit' => ['required', 'string', 'max:20'], 'reorderLevel' => ['required', 'integer', 'min:0', 'max:1000000'],
            'location' => ['nullable', 'string', 'max:120'], 'unitCost' => ['nullable', 'numeric', 'min:0'],
            'supplier' => ['nullable', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $id = $inventoryItem ?: (string) Str::uuid();
        $row = ['name' => $data['name'], 'sku' => $data['sku'] ?? '', 'category_id' => $data['categoryId'] ?? null,
            'quantity' => $data['quantity'], 'unit' => $data['unit'], 'reorder_level' => $data['reorderLevel'],
            'location' => $data['location'] ?? '', 'unit_cost' => $data['unitCost'] ?? null,
            'supplier' => $data['supplier'] ?? '', 'notes' => $data['notes'] ?? '', 'updated_at' => now()];
        if ($inventoryItem) {
            DB::table('inventory_items')->where('id', $id)->update($row);
        } else {
            DB::table('inventory_items')->insert(['id' => $id, ...$row, 'created_at' => now()]);
        }

        return response()->json(['success' => true, 'data' => ['ok' => true, 'id' => $id]], $inventoryItem ? 200 : 201);
    }

    public function adjustInventoryItem(Request $request, string $inventoryItem): JsonResponse
    {
        $this->requireIt($request);
        $data = $request->validate(['delta' => ['required', 'integer', 'min:-100000', 'max:100000']]);

        return response()->json(['success' => true, 'data' => ['ok' => true, 'quantity' => $this->adjustStock($inventoryItem, $data['delta'])]]);
    }

    public function deleteInventoryItem(Request $request, string $inventoryItem): JsonResponse
    {
        $this->requireIt($request);
        DB::table('inventory_items')->where('id', $inventoryItem)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function saveInventoryCategory(Request $request, ?string $inventoryCategory = null): JsonResponse
    {
        $this->requireIt($request);
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:80'], 'description' => ['nullable', 'string', 'max:400']]);
        $id = $inventoryCategory ?: (string) Str::uuid();
        $row = ['name' => $data['name'], 'description' => $data['description'] ?? '', 'updated_at' => now()];
        if ($inventoryCategory) {
            DB::table('inventory_categories')->where('id', $id)->update($row);
        } else {
            DB::table('inventory_categories')->insert(['id' => $id, ...$row, 'created_at' => now()]);
        }

        return response()->json(['success' => true, 'data' => ['ok' => true, 'id' => $id]], $inventoryCategory ? 200 : 201);
    }

    public function deleteInventoryCategory(Request $request, string $inventoryCategory): JsonResponse
    {
        $this->requireIt($request);
        DB::table('inventory_categories')->where('id', $inventoryCategory)->delete();

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function subscriptions(Request $request): JsonResponse
    {
        $this->requireIt($request);

        return response()->json(['success' => true, 'data' => DB::table('subscriptions')
            ->orderByRaw('end_date IS NULL, end_date ASC')->get()]);
    }

    public function uploadInvoice(Request $request): JsonResponse
    {
        $this->requireIt($request);
        $request->validate(['invoice' => ['required', 'file', 'max:15360', 'mimes:pdf,png,jpg,jpeg,webp']]);
        $file = $request->file('invoice');
        $path = $file->storeAs('subscription-invoices', Str::uuid().'.'.($file->extension() ?: 'bin'));

        return response()->json(['success' => true, 'data' => ['path' => $path, 'name' => $file->getClientOriginalName()]], 201);
    }

    public function downloadInvoice(Request $request): StreamedResponse
    {
        $this->requireIt($request);
        $data = $request->validate(['path' => ['required', 'string', 'max:500']]);
        abort_unless(Str::startsWith($data['path'], 'subscription-invoices/') && Storage::exists($data['path']), 404);

        return Storage::download($data['path'], $request->string('name')->value() ?: null);
    }

    public function saveSubscription(Request $request, ?string $subscription = null): JsonResponse
    {
        $this->requireIt($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:140'], 'vendor' => ['nullable', 'string', 'max:140'],
            'category' => ['nullable', 'string', 'max:60'], 'plan' => ['nullable', 'string', 'max:120'],
            'cost' => ['nullable', 'numeric', 'min:0'], 'currency' => ['required', 'string', 'max:8'],
            'billingCycle' => ['required', 'in:monthly,quarterly,yearly,one_time'], 'seats' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'startDate' => ['nullable', 'date'], 'endDate' => ['nullable', 'date'], 'autoRenew' => ['boolean'],
            'status' => ['required', 'in:active,cancelled,expired'], 'ownerId' => ['nullable', 'uuid', 'exists:users,id'],
            'accountUrl' => ['nullable', 'string', 'max:500'], 'notes' => ['nullable', 'string', 'max:4000'],
            'invoicePath' => ['nullable', 'string', 'max:500'], 'invoiceName' => ['nullable', 'string', 'max:255'],
        ]);
        if (! empty($data['invoicePath'])) {
            abort_unless(Str::startsWith($data['invoicePath'], 'subscription-invoices/'), 422);
        }
        $id = $subscription ?: (string) Str::uuid();
        $row = ['name' => $data['name'], 'vendor' => $data['vendor'] ?? '', 'category' => $data['category'] ?? 'software',
            'plan' => $data['plan'] ?? '', 'cost' => $data['cost'] ?? null, 'currency' => $data['currency'],
            'billing_cycle' => $data['billingCycle'], 'seats' => $data['seats'] ?? null, 'start_date' => $data['startDate'] ?? null,
            'end_date' => $data['endDate'] ?? null, 'auto_renew' => $data['autoRenew'] ?? false, 'status' => $data['status'],
            'owner_id' => $data['ownerId'] ?? null, 'account_url' => $data['accountUrl'] ?? null,
            'notes' => $data['notes'] ?? '', 'invoice_path' => $data['invoicePath'] ?? null,
            'invoice_name' => $data['invoiceName'] ?? null, 'updated_at' => now()];
        if ($subscription) {
            DB::table('subscriptions')->where('id', $id)->update($row);
        } else {
            DB::table('subscriptions')->insert(['id' => $id, ...$row, 'created_by' => $this->userId($request), 'created_at' => now()]);
        }

        return response()->json(['success' => true, 'data' => ['ok' => true, 'id' => $id]], $subscription ? 200 : 201);
    }

    public function deleteSubscription(Request $request, string $subscription): JsonResponse
    {
        $this->requireIt($request);
        $path = DB::table('subscriptions')->where('id', $subscription)->value('invoice_path');
        DB::table('subscriptions')->where('id', $subscription)->delete();
        if ($path) {
            Storage::delete($path);
        }

        return response()->json(['success' => true, 'data' => ['ok' => true]]);
    }

    public function subscriptionReminders(Request $request): JsonResponse
    {
        $this->requireIt($request);
        $due = DB::table('subscriptions')->where('status', 'active')->whereNotNull('end_date')
            ->whereBetween('end_date', [now()->toDateString(), now()->addDays(60)->toDateString()])->get();
        $recipients = UserRole::query()->whereIn('role', ['it_staff', 'it_manager', 'admin'])->pluck('user_id')->unique();
        $created = 0;
        foreach ($due as $subscription) {
            $days = now()->startOfDay()->diffInDays($subscription->end_date, false);
            foreach ($recipients as $userId) {
                $exists = Notification::query()->where('user_id', $userId)
                    ->where('title', 'Subscription renewal approaching')
                    ->where('body', 'like', '%'.$subscription->name.'%')
                    ->where('created_at', '>=', now()->subDays(14))->exists();
                if (! $exists) {
                    Notification::query()->create(['user_id' => $userId, 'title' => 'Subscription renewal approaching',
                        'body' => $subscription->name.' expires in '.$days.' day(s) on '.$subscription->end_date.'.']);
                    $created++;
                }
            }
        }

        return response()->json(['success' => true, 'data' => ['ok' => true, 'created' => $created]]);
    }

    private function adjustStock(string $itemId, int $delta): int
    {
        $quantity = (int) (DB::table('inventory_items')->where('id', $itemId)->value('quantity') ?? 0);
        $next = max(0, $quantity + $delta);
        DB::table('inventory_items')->where('id', $itemId)->update(['quantity' => $next, 'updated_at' => now()]);

        return $next;
    }

    private function storageUrl(string $path): string
    {
        return Storage::url($path);
    }
}
