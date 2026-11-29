<?php

namespace Marvel\Http\Controllers;

use Illuminate\Http\Request;
use Marvel\Facades\Payment;
use Marvel\Payments\Flutterwave;

class WebHookController extends CoreController
{

    public function stripe(Request $request)
    {
        return Payment::handleWebHooks($request);
    }

    public function paypal(Request $request)
    {
        return Payment::handleWebHooks($request);
    }

    public function tinkoff(Request $request)
    {
        try {
            $tinkoff = new \Marvel\Payment\Tinkoff();
            $tinkoff->handleWebHooks($request);
            return response()->json(['status' => 'ok']);
        } catch (\Throwable $e) {
            \Log::error('Tinkoff Webhook error', ['error' => $e->getMessage()]);
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

public function handleTinkoffWebhook(Request $request)
{
    // Подпись и данные от Tinkoff
    // Изменяй статус заказа
}





    public function intellectmoney(Request $request)
    {
        return Payment::handleWebHooks($request);
    }

    public function razorpay(Request $request)
    {
        return Payment::handleWebHooks($request);
    }
    public function mollie(Request $request)
    {
        return Payment::handleWebHooks($request);
    }
    public function sslcommerz(Request $request)
    {
        return Payment::handleWebHooks($request);
    }
    public function paystack(Request $request)
    {
        return Payment::handleWebHooks($request);
    }
    public function paymongo(Request $request)
    {
        return Payment::handleWebHooks($request);
    }
    public function xendit(Request $request)
    {
        return Payment::handleWebHooks($request);
    }
    public function iyzico(Request $request)
    {
        return Payment::handleWebHooks($request);
    }
    public function bitpay(Request $request)
    {
        return Payment::handleWebHooks($request);
    }
    public function coinbase(Request $request)
    {
        return Payment::handleWebHooks($request);
    }
    public function bkash(Request $request)
    {
        return Payment::handleWebHooks($request);
    }
    public function flutterwave(Request $request)
    {
        return Payment::handleWebHooks($request);
    }
    public function callback(Request $request)
    { 
        return Flutterwave::callback($request);
    }
    public function yookassa(Request $request)
    {
        try {
            $yookassa = new \Marvel\Payments\YooKassa();
            $yookassa->handleWebHooks($request);
            
            \Log::info('YooKassa Webhook processed successfully');
            
            return response()->json([
                'status' => 'ok',
                'message' => 'Webhook processed'
            ]);
        } catch (\Throwable $e) {
            \Log::error('YooKassa Webhook error', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 400);
        }
    }
    public function customWebhookExample(Request $request)
    {
        // Пример собственной логики обработки webhook
        return response()->json([
            'status' => 'success',
            'message' => 'Custom webhook received',
            'data' => $request->all(),
        ]);
    }
}
