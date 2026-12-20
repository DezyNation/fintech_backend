<?php

namespace App\Http\Controllers\Services\Payout;

use App\Http\Controllers\Controller;
use App\Http\Requests\PayoutRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * YSRPAY payout (OpenCSP platform).
 *
 * Request : POST {base_url}/API/Payout
 * Response: statuscode 1 = accepted, -1 = error
 *           status     1 = pending, 2 = success, 3 = failed, 4 = refund
 * Webhook : GET /api/callback/payout/ysrpay (see CallbackController::ysrpay)
 */
class YsrpayController extends Controller
{
    public function initiateTransaction(
        PayoutRequest $request,
        string $reference_id,
    ): array {
        $user = $request->user();

        $data = [
            "UserID" => (int) config("services.ysrpay.user_id"),
            "Token" => config("services.ysrpay.token"),
            "OutletID" => (int) config("services.ysrpay.outlet_id"),
            "PayoutRequest" => [
                "AccountNo" => (string) $request->account_number,
                "AmountR" => (float) $request->amount,
                "BankID" => (int) ($request->bank_id ??
                    config("services.ysrpay.default_bank_id")),
                "IFSC" => strtoupper($request->ifsc_code),
                "SenderMobile" => (string) $user->phone_number,
                "SenderName" =>
                    $user->name ??
                    trim("{$user->first_name} {$user->last_name}"),
                "SenderEmail" => (string) $user->email,
                "BeneName" => $request->beneficiary_name,
                "BeneMobile" => (string) $request->phone_number,
                "APIRequestID" => $reference_id,
                "SPKey" => $this->spKey($request->mode),
            ],
        ];

        try {
            $response = Http::asJson()
                ->acceptJson()
                ->timeout(60)
                ->post(
                    rtrim(config("services.ysrpay.base_url"), "/") .
                        "/API/Payout",
                    $data,
                );
        } catch (ConnectionException $e) {
            // Outcome unknown: keep the payout pending, the webhook settles it.
            Log::error("ysrpay_connection_error", [
                "reference_id" => $reference_id,
                "error" => $e->getMessage(),
            ]);
            $this->releaseLock($user->id);
            abort(504, "Payout gateway timed out. Transaction is pending.");
        }

        Log::info("ysrpay_response", [
            "reference_id" => $reference_id,
            "status" => $response->status(),
            "body" => $response->body(),
        ]);

        $decoded = $response->json();

        if ($response->failed() || !is_array($decoded)) {
            $this->releaseLock($user->id);
            abort(
                $response->failed() ? $response->status() : 502,
                $decoded["message"] ?? "Gateway Failure!",
            );
        }

        return $this->processResponse($decoded);
    }

    /**
     * YSRPAY does not document a status-check API; status arrives via webhook.
     */
    public function updateTransaction(string $reference_id): array
    {
        abort(
            400,
            "YSRPAY does not support status check. Status is updated via callback.",
        );
    }

    public function processResponse(array $response): array
    {
        $message = $response["message"] ?? ($response["msg"] ?? "");

        // statuscode -1 => request rejected by YSRPAY
        if ((int) ($response["statuscode"] ?? -1) !== 1) {
            return [
                "data" => [
                    "status" => "failed",
                    "message" => $message ?: "Transaction failed.",
                    "utr" => null,
                    "transaction_status" => "failed",
                ],
                "response" => $response,
            ];
        }

        $transaction_status = $this->mapStatus($response["status"] ?? 1);
        if ($transaction_status === "refunded") {
            // FlowController reverses the debit only on "failed"
            $transaction_status = "failed";
        }

        return [
            "data" => [
                "status" => "success",
                "message" => $message ?: "Transaction initiated.",
                // liveID holds the UTR on success, an error message otherwise
                "utr" =>
                    $transaction_status === "success"
                        ? $response["liveID"] ?? null
                        : null,
                "transaction_status" => $transaction_status,
            ],
            "response" => $response,
        ];
    }

    /**
     * 1 = pending, 2 = success, 3 = failed, 4 = refund
     */
    public static function mapStatus($status): string
    {
        return match ((int) $status) {
            2 => "success",
            3 => "failed",
            4 => "refunded",
            default => "pending",
        };
    }

    private function spKey(?string $mode): string
    {
        return match (strtolower((string) $mode)) {
            "neft" => "NEFT",
            "rtgs" => "RTGS",
            default => "IMPS",
        };
    }
}
