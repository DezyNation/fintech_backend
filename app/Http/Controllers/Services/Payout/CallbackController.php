<?php

namespace App\Http\Controllers\Services\Payout;

use App\Http\Controllers\Controller;
use App\Http\Controllers\TransactionController;
use App\Models\Payout;
use App\Models\Transaction;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CallbackController extends Controller
{
    public function eko(Request $request)
    {
        Log::info(["callback-eko" => $request->all()]);
        $response = DB::transaction(function () use ($request) {
            $transaction = Transaction::where(
                "reference_id",
                $request->client_ref_id,
            )->firstOrFail();
            $lock = $this->lockRecords($transaction->user_id);

            if (!$lock->get()) {
                throw new HttpResponseException(
                    response()->json(
                        ["data" => ["message" => "Failed to acquire lock"]],
                        423,
                    ),
                );
            }

            if (in_array($request["tx_status"], [1, 4])) {
                if ($transaction->status == "failed") {
                    return response("Success", 200);
                }
                TransactionController::reverseTransaction(
                    $transaction->reference_id,
                );
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "failed",
                    "utr" => $request["bank_ref_num"],
                ]);
            } elseif ($request["tx_status"] == 0) {
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "success",
                    "utr" => $request["bank_ref_num"],
                ]);
            }

            $lock->release();
            return response("Success", 200);
        }, 2);

        return $response;
    }

    public function safexpay(Request $request)
    {
        Log::info(["callback-sxpay" => $request->all()]);
        $request->validate([
            "payload" => ["required"],
        ]);

        $response = DB::transaction(function () use ($request) {
            $controller = new SafexpayController();
            $decryption = $controller->decrypt(
                $request->payload,
                config("services.safexpay.merchant_key"),
                config("services.safexpay.iv"),
            );

            $transaction = Transaction::where(
                "reference_id",
                $decryption->transactionDetails->orderRefNo,
            )->firstOrFail();
            $lock = $this->lockRecords($transaction->user_id);

            if (!$lock->get()) {
                throw new HttpResponseException(
                    response()->json(
                        ["data" => ["message" => "Failed to acquire lock"]],
                        423,
                    ),
                );
            }

            if (
                in_array(
                    strtolower($decryption->transactionDetails->txnStatus),
                    ["failed", "reversed"],
                )
            ) {
                if (
                    $transaction->status == "failed" ||
                    $transaction->status == "reversed"
                ) {
                    return response("Success", 200);
                }
                TransactionController::reverseTransaction(
                    $transaction->reference_id,
                );
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "failed",
                    "utr" => $decryption->transactionDetails->bankRefNo ?? null,
                ]);
            } elseif (
                strtolower($decryption->transactionDetails->txnStatus) ==
                "success"
            ) {
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "success",
                    "utr" => $decryption->transactionDetails->bankRefNo ?? null,
                ]);
            }

            $lock->release();
            return response("Success", 200);
        }, 2);

        return $response;
    }

    public function groscope(Request $request)
    {
        Log::info(["callback-gro" => $request->all()]);

        $response = DB::transaction(function () use ($request) {
            $transaction = Transaction::where(
                "reference_id",
                $request["data"]["order_id"],
            )->firstOrFail();
            $lock = $this->lockRecords($transaction->user_id);

            if (!$lock->get()) {
                throw new HttpResponseException(
                    response()->json(
                        ["data" => ["message" => "Failed to acquire lock"]],
                        423,
                    ),
                );
            }

            if (
                in_array(strtolower($request["data"]["status"]), [
                    "failed",
                    "reversed",
                ])
            ) {
                if (
                    $transaction->status == "failed" ||
                    $transaction->status == "reversed"
                ) {
                    return response("Success", 200);
                }
                TransactionController::reverseTransaction(
                    $transaction->reference_id,
                );
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "failed",
                    "utr" => $request["data"]["utr_number"] ?? null,
                ]);
            } elseif (strtolower($request["data"]["status"]) == "success") {
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "success",
                    "utr" => $request["data"]["utr_number"] ?? null,
                ]);
            }

            $lock->release();
            return response("Success", 200);
        }, 2);

        return $response;
    }

    public function payninja(Request $request)
    {
        Log::info(["callback-pnja" => $request->all()]);

        $data = DB::transaction(function () use ($request) {
            $data = json_decode(
                PayninjaController::encryptDecrypt(
                    "decrypt",
                    $request["data"],
                    "d0143bc26b3d1c9a4f0d254bf7527268",
                    $request["iv"],
                ),
                1,
            );
            $transaction = Transaction::where(
                "reference_id",
                $data["merchant_reference_id"],
            )->firstOrFail();
            $lock = $this->lockRecords($transaction->user_id);

            if (!$lock->get()) {
                throw new HttpResponseException(
                    response()->json(
                        ["data" => ["message" => "Failed to acquire lock"]],
                        423,
                    ),
                );
            }

            if (in_array(strtolower($data["status"]), ["failed", "reversed"])) {
                if (
                    $transaction->status == "failed" ||
                    $transaction->status == "reversed"
                ) {
                    return response("Success", 200);
                }
                TransactionController::reverseTransaction(
                    $transaction->reference_id,
                );
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "failed",
                    "utr" => $data["utr"] ?? null,
                ]);
            } elseif (strtolower($data["status"]) == "success") {
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "success",
                    "utr" => $data["utr"] ?? null,
                ]);
            }

            $lock->release();
            return response("Success", 200);
        }, 2);

        return $data;
    }

    public function cashfree(Request $request)
    {
        Log::info(["callback-cf" => $request->all()]);

        if (
            $request->has("type") &&
            in_array(strtolower($request->type), [
                "transfer_rejected",
                "transfer_reversed",
                "transfer_failed",
                "transfer_acknowledged",
                "transfer_success",
                "transfer_approved",
            ])
        ) {
            $response = DB::transaction(function () use ($request) {
                $transaction = Transaction::where(
                    "reference_id",
                    $request["data"]["transfer_id"],
                )->firstOrFail();
                $lock = $this->lockRecords($transaction->user_id);

                if (!$lock->get()) {
                    throw new HttpResponseException(
                        response()->json(
                            ["data" => ["message" => "Failed to acquire lock"]],
                            423,
                        ),
                    );
                }

                if (
                    in_array(strtolower($request["type"]), [
                        "transfer_rejected",
                        "transfer_reversed",
                        "transfer_failed",
                    ])
                ) {
                    if (
                        $transaction->status == "failed" ||
                        $transaction->status == "success"
                    ) {
                        return response("Success", 200);
                    }
                    TransactionController::reverseTransaction(
                        $transaction->reference_id,
                    );
                    Payout::where(
                        "reference_id",
                        $transaction->reference_id,
                    )->update([
                        "status" => "failed",
                        "utr" => $request["data"]["transfer_utr"] ?? null,
                    ]);
                } elseif (
                    in_array(strtolower($request["type"]), [
                        "transfer_acknowledged",
                        "transfer_success",
                        "transfer_approved",
                    ])
                ) {
                    Payout::where(
                        "reference_id",
                        $transaction->reference_id,
                    )->update([
                        "status" => "success",
                        "utr" => $request["data"]["transfer_utr"] ?? null,
                    ]);
                }

                $lock->release();
                return response("Success", 200);
            }, 2);
            return $response;
        } else {
            return response("Success", 200);
        }
    }

    public function flipzik(Request $request)
    {
        Log::info(["callback-fz" => $request->all()]);
        $response = DB::transaction(function () use ($request) {
            $transaction = Transaction::where(
                "reference_id",
                $request["data"]["object"]["merchant_order_id"],
            )->first();
            if (!$transaction || empty($transaction) || is_null($transaction)) {
                Log::info(["404-fz" => ["Transaction not found"]]);
                return response("Success", 200);
            }
            $lock = $this->lockRecords($transaction->user_id);

            if (!$lock->get()) {
                throw new HttpResponseException(
                    response()->json(
                        ["data" => ["message" => "Failed to acquire lock"]],
                        200,
                    ),
                );
            }

            if (
                strtolower($request["data"]["object"]["status"]) == "success" &&
                strtolower($request["data"]["object"]["master_status"]) ==
                    "success"
            ) {
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "success",
                    "utr" =>
                        $request["data"]["object"]["bank_reference_id"] ?? null,
                ]);
            } elseif (
                strtolower($request["data"]["object"]["status"]) == "failed" &&
                strtolower($request["data"]["object"]["master_status"]) ==
                    "failed"
            ) {
                if (
                    $transaction->status == "failed" ||
                    $transaction->status == "success"
                ) {
                    return response("Success", 200);
                }
                TransactionController::reverseTransaction(
                    $transaction->reference_id,
                );
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "failed",
                    "utr" =>
                        $request["data"]["object"]["bank_reference_id"] ?? null,
                ]);
            }

            $lock->release();
            return response("Success", 200);
        }, 2);

        return $response;
    }

    public function runpaisa(Request $request)
    {
        Log::info(["clbck-rp" => $request->all()]);
        $response = DB::transaction(function () use ($request) {
            $transaction = Transaction::where(
                "reference_id",
                $request["order_id"],
            )->first();
            if (!$transaction || empty($transaction) || is_null($transaction)) {
                Log::info(["404-rp" => ["Transaction not found"]]);
                return response("Success", 200);
            }
            $lock = $this->lockRecords($transaction->user_id);

            if (!$lock->get()) {
                throw new HttpResponseException(
                    response()->json(
                        ["data" => ["message" => "Failed to acquire lock"]],
                        200,
                    ),
                );
            }

            if (strtolower($request["status"]) == "success") {
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "success",
                    "utr" => $request["utr_no"] ?? null,
                ]);
            } elseif (strtolower($request["status"]) == "failed") {
                if (
                    $transaction->status == "failed" ||
                    $transaction->status == "success"
                ) {
                    return response("Success", 200);
                }
                TransactionController::reverseTransaction(
                    $transaction->reference_id,
                );
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "failed",
                    "utr" => $request["utr_no"] ?? null,
                ]);
            }
            $lock->release();
            return response("Success", 200);
        }, 2);

        return $response;
    }

    public function checkAuth($header)
    {
        $username = "procurn_pd_5489347";
        $password = "@40Kmph00";
        if (preg_match('/Basic\s+(.*)$/i', $header, $matches)) {
            $decoded = base64_decode($matches[1]);
            [$user, $pass] = explode(":", $decoded, 2);

            if ($user === $username && $pass === $password) {
                $hasValidCredentials = true;
            }
        }

        if (!$hasValidCredentials) {
            $hasValidCredentials = false;
        }

        return $hasValidCredentials;
    }

    public function aeronpay(Request $request)
    {
        Log::info(["clbck-arp" => $request->all()]);

        $response = DB::transaction(function () use ($request) {
            $transaction = Transaction::where(
                "reference_id",
                $request["client_referenceId"],
            )->first();
            if (!$transaction || empty($transaction) || is_null($transaction)) {
                Log::info(["404-rp" => ["Transaction not found"]]);
                return response("Success", 200);
            }
            $lock = $this->lockRecords($transaction->user_id);

            if (!$lock->get()) {
                throw new HttpResponseException(
                    response()->json(
                        ["data" => ["message" => "Failed to acquire lock"]],
                        200,
                    ),
                );
            }

            if (strtolower($request["status"]) == "success") {
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "success",
                    "utr" => $request["utr"] ?? null,
                ]);
            } elseif (
                in_array(strtolower($request["status"]), ["failed", "rejected"])
            ) {
                if (
                    $transaction->status == "failed" ||
                    $transaction->status == "success"
                ) {
                    return response("Success", 200);
                }
                TransactionController::reverseTransaction(
                    $transaction->reference_id,
                );
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "failed",
                    "utr" => $request["utr"] ?? null,
                ]);
            }
            $lock->release();
            return response("Success", 200);
        }, 2);

        return $response;
    }

    public function universepay(Request $request)
    {
        $response = DB::transaction(function () use ($request) {
            $transaction = Transaction::where(
                "reference_id",
                $request["orderId"],
            )->first();
            if (!$transaction || empty($transaction) || is_null($transaction)) {
                Log::info(["404-up" => ["Transaction not found"]]);
                return response("Success", 200);
            }
            $lock = $this->lockRecords($transaction->user_id);

            if (!$lock->get()) {
                throw new HttpResponseException(
                    response()->json(
                        ["data" => ["message" => "Failed to acquire lock"]],
                        200,
                    ),
                );
            }

            if (strtolower($request["status"]) == "completed") {
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "success",
                    "utr" => $request["utr"] ?? null,
                ]);
            } elseif (
                in_array(strtolower($request["status"]), [
                    "failed",
                    "rejected",
                    "declined",
                    "error",
                ])
            ) {
                if (
                    $transaction->status == "failed" ||
                    $transaction->status == "success"
                ) {
                    return response("Success", 200);
                }
                TransactionController::reverseTransaction(
                    $transaction->reference_id,
                );
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "failed",
                    "utr" => $request["utr"] ?? null,
                ]);
            }
            $lock->release();
            return response("Success", 200);
        }, 2);

        return $response;
    }

    public function paylive(Request $request)
    {
        $response = DB::transaction(function () use ($request) {
            Log::info("Paylive callback received", $request->all());
            $transaction = Transaction::where(
                "reference_id",
                $request["client_transction_id"],
            )->first();
            if (!$transaction || empty($transaction) || is_null($transaction)) {
                Log::info(["404-up" => ["Transaction not found"]]);
                return response("Success", 200);
            }
            $lock = $this->lockRecords($transaction->user_id);

            if (!$lock->get()) {
                throw new HttpResponseException(
                    response()->json(
                        ["data" => ["message" => "Failed to acquire lock"]],
                        200,
                    ),
                );
            }

            if (strtolower($request["status"]) == "success") {
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "success",
                    "utr" => $request["utr"] ?? null,
                ]);
            } elseif (
                in_array(strtolower($request["status"]), [
                    "failed",
                    "rejected",
                    "declined",
                    "error",
                ])
            ) {
                if (
                    $transaction->status == "failed" ||
                    $transaction->status == "success"
                ) {
                    return response("Success", 200);
                }
                TransactionController::reverseTransaction(
                    $transaction->reference_id,
                );
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "failed",
                    "utr" => $request["utr"] ?? null,
                ]);
            }
            $lock->release();
            return response("Success", 200);
        }, 2);

        return $response;
    }

    public function rafifintech(Request $request)
    {
        Log::info(["callback-rafi" => $request->all()]);

        $data = DB::transaction(function () use ($request) {
            $transaction = Transaction::where(
                "reference_id",
                $request["data"]["clientRefId"],
            )->firstOrFail();
            $lock = $this->lockRecords($transaction->user_id);

            if (!$lock->get()) {
                throw new HttpResponseException(
                    response()->json(
                        ["data" => ["message" => "Failed to acquire lock"]],
                        423,
                    ),
                );
            }

            if ($request["event"] == "payout.transfer.failed") {
                if (
                    $transaction->status == "failed" ||
                    $transaction->status == "reversed"
                ) {
                    return response("Success", 200);
                }
                TransactionController::reverseTransaction(
                    $transaction->reference_id,
                );
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "failed",
                    "utr" => $request["data"]["utr"] ?? null,
                ]);
            } elseif ($request["event"] == "payout.transfer.success") {
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "success",
                    "utr" => $request["data"]["utr"] ?? null,
                ]);
            }

            $lock->release();
            return response("Success", 200);
        }, 2);

        return $data;
    }

    public function branchx(Request $request)
    {
        Log::info(["callback-branchx" => $request->all()]);

        $data = DB::transaction(function () use ($request) {
            $transaction = Transaction::where(
                "reference_id",
                $request["requestId"],
            )->firstOrFail();
            $lock = $this->lockRecords($transaction->user_id);

            if (!$lock->get()) {
                throw new HttpResponseException(
                    response()->json(
                        ["data" => ["message" => "Failed to acquire lock"]],
                        423,
                    ),
                );
            }

            if (strtolower($request["status"]) == "success") {
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "success",
                    "utr" => $request["utr"] ?? null,
                ]);
            } elseif (
                in_array(strtolower($request["status"]), [
                    "failed",
                    "rejected",
                    "declined",
                    "error",
                ])
            ) {
                if (
                    $transaction->status == "failed" ||
                    $transaction->status == "success"
                ) {
                    return response("Success", 200);
                }
                TransactionController::reverseTransaction(
                    $transaction->reference_id,
                );
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "failed",
                    "utr" => $request["utr"] ?? null,
                ]);
            }
        }, 2);

        return $data;
    }

    public function m2money(Request $request)
    {
        Log::info(["callback-m2m" => $request->all()]);

        $data = DB::transaction(function () use ($request) {
            $transaction = Transaction::where(
                "reference_id",
                $request["data"]["clientRefId"],
            )->firstOrFail();

            $lock = $this->lockRecords($transaction->user_id);

            if (!$lock->get()) {
                throw new HttpResponseException(
                    response()->json(
                        ["data" => ["message" => "Failed to acquire lock"]],
                        423,
                    ),
                );
            }

            if ($request["event"] === "payout.transfer.failed") {
                if (
                    $transaction->status === "failed" ||
                    $transaction->status === "reversed"
                ) {
                    return response("Success", 200);
                }

                TransactionController::reverseTransaction(
                    $transaction->reference_id,
                );

                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "failed",
                    "utr" => $request["data"]["utr"] ?? null,
                ]);
            } elseif ($request["event"] === "payout.transfer.success") {
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "success",
                    "utr" => $request["data"]["utr"] ?? null,
                ]);
            }

            $lock->release();
            return response("Success", 200);
        }, 2);

        return $data;
    }

    public function zaypay(Request $request)
    {
        Log::info(["callback-zaypay" => $request->all()]);

        $data = DB::transaction(function () use ($request) {
            $transaction = Transaction::where(
                "reference_id",
                $request["transaction_id"],
            )->firstOrFail();

            $lock = $this->lockRecords($transaction->user_id);

            if (!$lock->get()) {
                throw new HttpResponseException(
                    response()->json(
                        ["data" => ["message" => "Failed to acquire lock"]],
                        423,
                    ),
                );
            }

            $status = strtolower($request["transactioninfo"]["status"] ?? "");

            if ($status === "success" && $request["result"] === true) {
                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "success",
                    "utr" => $request["transactioninfo"]["utr_no"] ?? null,
                ]);
            } elseif ($status === "failed" || $request["result"] === false) {
                if (
                    $transaction->status === "failed" ||
                    $transaction->status === "reversed"
                ) {
                    return response("Success", 200);
                }

                TransactionController::reverseTransaction(
                    $transaction->reference_id,
                );

                Payout::where(
                    "reference_id",
                    $transaction->reference_id,
                )->update([
                    "status" => "failed",
                    "utr" => $request["transactioninfo"]["utr_no"] ?? null,
                ]);
            }

            $lock->release();
            return response("Success", 200);
        }, 2);

        return $data;
    }

    /**
     * YSRPAY webhook (GET).
     * ?status=2&mobile=..&amount=5000.00&rpid=S..&agentid=<our reference_id>&opid=<UTR>&msg=..
     * status: 1 = pending, 2 = success, 3 = failed, 4 = refund
     */
    public function ysrpay(Request $request)
    {
        Log::info(["callback-ysrpay" => $request->all(), "ip" => $request->ip()]);

        $allowed_ips = array_filter(
            array_map("trim", explode(",", (string) config("services.ysrpay.callback_ips"))),
        );
        if (!empty($allowed_ips) && !in_array($request->ip(), $allowed_ips, true)) {
            Log::warning("ysrpay_callback_ip_rejected", ["ip" => $request->ip()]);
            return response("Forbidden", 403);
        }

        $reference_id = (string) ($request->query("agentid") ?? $request->query("AGENTID"));
        $rpid = (string) ($request->query("rpid") ?? $request->query("RPID"));
        $status = YsrpayController::mapStatus($request->query("status") ?? $request->query("STATUS"));
        $utr = $request->query("opid") ?? $request->query("OPID");

        if ($reference_id === "" || $rpid === "") {
            return response("Invalid callback", 400);
        }

        return DB::transaction(function () use ($request, $reference_id, $rpid, $status, $utr) {
            $payout = Payout::where("reference_id", $reference_id)
                ->where("provider", "ysrpay")
                ->lockForUpdate()
                ->first();

            if (!$payout) {
                Log::info("ysrpay_callback_payout_not_found", ["reference_id" => $reference_id]);
                return response("Success", 200);
            }

            // Webhook is unsigned GET: accept it only if it carries the rpid
            // YSRPAY returned to us at initiation and the same amount.
            $stored_rpid = (string) ($payout->metadata["rpid"] ?? "");
            $amount = $request->query("amount") ?? $request->query("AMOUNT");
            if (
                $stored_rpid === "" ||
                !hash_equals($stored_rpid, $rpid) ||
                ($amount !== null && abs((float) $amount - (float) $payout->amount) > 0.009)
            ) {
                Log::warning("ysrpay_callback_mismatch", [
                    "reference_id" => $reference_id,
                    "rpid" => $rpid,
                    "amount" => $amount,
                ]);
                return response("Invalid callback", 400);
            }

            // Already settled: never refund or flip twice.
            if (in_array($payout->status, ["failed", "reversed", "refunded", "refund", "success"])) {
                return response("Success", 200);
            }

            $lock = $this->lockRecords($payout->user_id);
            if (!$lock->get()) {
                throw new HttpResponseException(
                    response()->json(["data" => ["message" => "Failed to acquire lock"]], 423),
                );
            }

            if ($status === "success") {
                $payout->update(["status" => "success", "utr" => $utr]);
            } elseif (in_array($status, ["failed", "refunded"])) {
                TransactionController::reverseTransaction($payout->reference_id);
                $payout->update([
                    "status" => $status,
                    "description" => $request->query("msg") ?? $payout->description,
                ]);
            }

            $lock->release();
            return response("Success", 200);
        }, 2);
    }
}
