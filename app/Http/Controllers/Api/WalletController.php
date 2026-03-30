<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Models\TopUpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class WalletController extends Controller
{
    /**
     * Get wallet with latest transactions
     * GET /api/driver/wallet
     */
    public function show()
    {
        $driver = Auth::user()->driver;

        if (!$driver) {
            return response()->json(['error' => 'Driver not found'], 404);
        }

        $wallet = Wallet::firstOrCreate(
            ['driver_id' => $driver->id],
            [
                'balance' => 0,
                'is_blocked' => false,
                'currency' => 'Bs',
            ]
        );

        // Get last 20 transactions
        $transactions = WalletTransaction::where('wallet_id', $wallet->id)
            ->orderBy('created_at', 'desc')
            ->take(20)
            ->get()
            ->map(function ($txn) {
                return [
                    'id' => $txn->id,
                    'type' => $txn->type,
                    'amount' => $txn->amount,
                    'direction' => $txn->direction,
                    'referenceType' => $txn->reference_type,
                    'referenceId' => $txn->reference_id,
                    'createdAt' => $txn->created_at->toIso8601String(),
                ];
            });

        return response()->json([
            'success' => true,
            'wallet' => [
                'id' => $wallet->id,
                'balance' => $wallet->balance,
                'isBlocked' => $wallet->is_blocked,
                'blockedReason' => $wallet->blocked_reason,
                'currency' => $wallet->currency,
                'updatedAt' => $wallet->updated_at->toIso8601String(),
            ],
            'transactions' => $transactions,
        ]);
    }

    /**
     * Get all transactions (paginated)
     * GET /api/driver/wallet/transactions
     */
    public function transactions(Request $request)
    {
        $driver = Auth::user()->driver;
        $wallet = Wallet::where('driver_id', $driver->id)->first();

        if (!$wallet) {
            return response()->json(['error' => 'Wallet not found'], 404);
        }

        $transactions = WalletTransaction::where('wallet_id', $wallet->id)
            ->orderBy('created_at', 'desc')
            ->paginate(50);

        return response()->json([
            'success' => true,
            'data' => $transactions->map(function ($txn) {
                return [
                    'id' => $txn->id,
                    'type' => $txn->type,
                    'amount' => $txn->amount,
                    'direction' => $txn->direction,
                    'referenceType' => $txn->reference_type,
                    'referenceId' => $txn->reference_id,
                    'createdByAdminId' => $txn->created_by_admin_id,
                    'createdAt' => $txn->created_at->toIso8601String(),
                ];
            }),
            'pagination' => [
                'currentPage' => $transactions->currentPage(),
                'lastPage' => $transactions->lastPage(),
                'total' => $transactions->total(),
            ],
        ]);
    }

    /**
     * Request top-up via WhatsApp
     * POST /api/driver/wallet/topup-request
     */
    public function requestTopUp(Request $request)
    {
        $request->validate([
            'amount' => 'required|integer|min:10|max:1000',
            'method' => 'required|in:WHATSAPP,BANK_TRANSFER,QR',
        ]);

        $driver = Auth::user()->driver;
        $wallet = Wallet::where('driver_id', $driver->id)->first();

        if (!$wallet) {
            return response()->json(['error' => 'Wallet not found'], 404);
        }

        $topUp = TopUpRequest::create([
            'driver_id' => $driver->id,
            'wallet_id' => $wallet->id,
            'amount' => $request->amount,
            'method' => $request->method,
            'status' => 'pending',
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Top-up request created',
            'data' => [
                'id' => $topUp->id,
                'amount' => $topUp->amount,
                'status' => $topUp->status,
                'whatsappNumber' => config('app.support_whatsapp', '59170000000'),
                'referenceMessage' => "Hola, solicito recarga de {$topUp->amount} Bs. ID: {$topUp->id}",
            ],
        ], 201);
    }
}
