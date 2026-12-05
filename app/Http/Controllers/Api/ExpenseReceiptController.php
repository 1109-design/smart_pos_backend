<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DeviceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The slip photo of a cash expense paid out of a till drawer. The till
 * names the expense (its id, picked before the expense exists — the
 * pay-out may still be waiting for a manager's approval) and the file is
 * kept at expense-receipts/{id}.{ext}, the same path the expense's
 * receipt_path already carries, so every device can show it.
 */
class ExpenseReceiptController extends Controller
{
    public function __construct(private readonly DeviceResolver $deviceResolver) {}

    public function store(Request $request, string $expenseId): JsonResponse
    {
        if (! $this->deviceResolver->fromRequest($request)) {
            return response()->json(['message' => 'Device is not paired to a business.'], 403);
        }
        if (! Str::isUuid($expenseId)) {
            return response()->json(['message' => 'Not an expense id.'], 422);
        }

        $data = $request->validate([
            'receipt' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:8192'],
        ]);

        $extension = strtolower($data['receipt']->getClientOriginalExtension() ?: $data['receipt']->extension());
        if ($extension === 'jpeg') {
            $extension = 'jpg';
        }
        $path = $data['receipt']->storeAs('expense-receipts', "{$expenseId}.{$extension}", 'public');

        return response()->json([
            'path' => $path,
            'url' => Storage::disk('public')->url($path),
        ]);
    }
}
