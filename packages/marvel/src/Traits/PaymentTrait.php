<?php

namespace Marvel\Traits;

use App\Services\DigitalProducts\DigitalOrderFulfillmentService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Marvel\Database\Models\Order;
use Marvel\Database\Models\Product;
use Marvel\Database\Models\Variation;
use Marvel\Database\Models\OrderedFile;
use Marvel\Database\Models\Purchase;
use Marvel\Database\Models\PaymentGateway;
use Marvel\Database\Models\Settings;
use Marvel\Exceptions\MarvelException;
use Marvel\Database\Models\PaymentMethod;
use Marvel\Database\Models\PaymentIntent;
use Marvel\Enums\PaymentGatewayType;
use Marvel\Enums\PaymentStatus;
use Marvel\Events\PaymentMethods;
use Marvel\Facades\Payment;
use Symfony\Component\HttpKernel\Exception\HttpException;

trait PaymentTrait
{

    /**
     * attachPaymentIntent
     *
     * @param  string $order_tracking_number
     * @return PaymentIntent
     */
    public function attachPaymentIntent($order_tracking_number)
    {
        return PaymentIntent::where(function ($query) use ($order_tracking_number) {
            $query->where('tracking_number', '=', $order_tracking_number)
                ->orWhere('order_id', '=', $order_tracking_number);
        })->first();
    }

    /**
     * processPaymentIntent
     *
     * @param  mixed  $request
     * @param  mixed  $settings
     * @return object
     * @throws Exception
     */
    public function processPaymentIntent($request, Settings $settings): object
    {
        try {
            $chosen_payment_gateway = '';
            $is_payment_intent_exists = false;

            $order_tracking_number = $request['tracking_number'];
            $requested_payment_gateway = strtoupper($request['payment_gateway']);
            $order = $this->fetchOrderByTrackingNumber($order_tracking_number);
            $initial_payment_gateway = strtoupper($order->payment_gateway);

            if ($requested_payment_gateway !== $initial_payment_gateway) {
                $chosen_payment_gateway = strtoupper(strtolower($request['payment_gateway']));
            } else {
                if (isset($settings->options['paymentGateway'])) {
                    foreach ($settings->options['paymentGateway'] as $key => $available_gateway) {
                        if (strtoupper($available_gateway['name']) === $requested_payment_gateway) {
                            $chosen_payment_gateway = strtoupper($available_gateway['name']);
                        }
                    }
                }
            }

            if (isset($chosen_payment_gateway) && !empty($chosen_payment_gateway)) {
                $is_payment_intent_exists = $this->paymentIntentExists($order_tracking_number, $chosen_payment_gateway);
                if (!$is_payment_intent_exists) {

                    $newPaymentIntent = $this->savePaymentIntent($order, $chosen_payment_gateway, $request);

                    if ($request['recall_gateway'] && isset($newPaymentIntent)) {
                        $this->deleteOlderPaymentIntent($order_tracking_number, strtoupper(strtolower($order->payment_gateway)));
                        $this->updateOrderData($initial_payment_gateway, $chosen_payment_gateway, $order);
                    }
                    return $newPaymentIntent;
                }
            }

            $result = PaymentIntent::where(function ($query) use ($order_tracking_number) {
                $query->where('tracking_number', '=', $order_tracking_number)
                    ->orWhere('order_id', '=', $order_tracking_number);
            })->where('payment_gateway', '=', strtoupper($chosen_payment_gateway))->first();
            if (!$result) {
                return (object)[
                    'error' => true,
                    'message' => 'PaymentIntent not found',
                    'order_tracking_number' => $order_tracking_number,
                    'payment_gateway' => $chosen_payment_gateway
                ];
            }
            return $result;
        } catch (\Throwable $e) {
            throw $e;
        }
    }


    /**
     * paymentIntentExists
     *
     * @param  string $order_tracking_number
     * @param  string $payment_gateway
     * @return bool
     */
    public function paymentIntentExists(string $order_tracking_number, string $payment_gateway): bool
    {
        return PaymentIntent::where(function ($query) use ($order_tracking_number) {
            $query->where('tracking_number', '=', $order_tracking_number)
                ->orWhere('order_id', '=', $order_tracking_number);
        })->where('payment_gateway', '=', strtoupper($payment_gateway))->exists();
    }

    /**
     * deleteOlderPaymentIntent
     *
     * @param  string $order_tracking_number
     * @param  string $payment_gateway
     * @return object
     */
    public function deleteOlderPaymentIntent(string $order_tracking_number, string $payment_gateway)
    {
        return PaymentIntent::where(function ($query) use ($order_tracking_number) {
            $query->where('tracking_number', '=', $order_tracking_number)
                ->orWhere('order_id', '=', $order_tracking_number);
        })->where('payment_gateway', '=', strtoupper($payment_gateway))->forceDelete();
    }


    /**
     * updateOrderData
     *
     * @param  string $initial_payment_gateway
     * @param  string $chosen_payment_gateway
     * @param  object $order
     * @return void
     */
    public function updateOrderData(string $initial_payment_gateway, string $chosen_payment_gateway, object $order): void
    {
        $order['altered_payment_gateway'] = $initial_payment_gateway;
        $order['payment_gateway'] = strtoupper($chosen_payment_gateway);
        $order->save();
        try {
            $children = json_decode($order->children);
        } catch (\Throwable $th) {
            $children = $order->children;
        }
        if (is_array($children) && count($children)) {
            foreach ($order->children as $child_order) {
                $child_order->payment_gateway = strtoupper($chosen_payment_gateway);
                $child_order->altered_payment_gateway = $initial_payment_gateway;
                $child_order->save();
            }
        }
    }


    /**
     * savePaymentIntent
     *
     * @param  mixed $order
     * @param  string $payment_gateway
     * @param  mixed $request
     * @return object
     */
    public function savePaymentIntent($order, $payment_gateway, $request)
    {
        return PaymentIntent::create([
            'order_id'            => $order->id,
            "tracking_number"     => $order->tracking_number,
            "payment_gateway"     => $payment_gateway,
            "payment_intent_info" => $this->createPaymentIntent($order, $request, $payment_gateway),
        ]);
    }


    /**
     * createPaymentIntent
     *
     * @param  mixed  $order
     * @param  mixed  $request
     * @param  string $payment_gateway
     * @return array
     * @throws Exception
     */
    public function createPaymentIntent(Order $order, Request $request, string $payment_gateway): array
    {
        $created_intent = [
            "amount"                => $order->paid_total - intval($order->wallet_point?->amount),
            "order_tracking_number" => $order->tracking_number,
        ];
        if ($request->user() !== null) {
            $created_intent["user_email"] = $order->customer->email;
        }

        if ($request->user() !== null) {
            $created_intent["user_email"] = $order->customer->email;
        }

        if ($request->user() !== null && strtoupper($payment_gateway) === PaymentGatewayType::STRIPE) {
            $customer = $this->createPaymentCustomer($request);
            $created_intent["customer"] = $customer["customer_id"];
        }
        if (strtoupper($payment_gateway) === PaymentGatewayType::IYZICO) {
            $created_intent["ip"] = $request->ip();
        }

        if (strtoupper($payment_gateway) === PaymentGatewayType::PAYMONGO) {
            $created_intent['selected_payment_path'] = $request['payment_sub_gateway'];
        }

        return Payment::getIntent($created_intent);
    }


    /**
     * findByTrackingNumber
     *
     * @param  string $tracking_number
     * @return object
     */
    public function fetchOrderByTrackingNumber(string $tracking_number): object
    {
        try {
            return Order::where('id', "=", $tracking_number)->orWhere('tracking_number', $tracking_number)->first();
        } catch (\Exception $e) {
            throw new HttpException(404, NOT_FOUND);
        }
    }

    /**
     * saveCard
     *
     * @param  mixed $payment_method
     * @param  mixed $request
     * @return PaymentMethod
     */
    public function saveCard($payment_method, $request): PaymentMethod
    {
        // brand & network are equivalent with razorpay & stripe, "network" in marvel DB
        // type & funding are equivalent with razorpay & stripe, "type" in marvel DB

        try {
            $customers_gateway = PaymentGateway::where('user_id', '=', $request->user()->id)->where('gateway_name', '=', $request->payment_gateway)->first();

            // if first card, then set as default.
            $default = false;
            if (is_null(PaymentMethod::first())) {
                $default = true;
            } else {
                $default = $request->default_card;
            }
            /* Updating the default card to false if the payment gateway is stripe. */
            if ($default) {
                PaymentMethod::where([
                    "default_card"       => true,
                    "payment_gateway_id" =>  $customers_gateway->id,
                ])->update(['default_card' => false]);
            }

            $payment_method = PaymentMethod::create([
                'method_key'         => $payment_method->id,
                "payment_gateway_id" => $customers_gateway->id,
                "default_card"       => $default,
                "fingerprint"        => $payment_method->card->fingerprint,
                "owner_name"         => $payment_method->billing_details->name,
                "last4"              => $payment_method->card->last4,
                "expires"            => $payment_method->card->exp_month . "/" . $payment_method->card->exp_year,
                "network"            => $payment_method->card->brand,
                "type"               => $payment_method->card->funding,
                "origin"             => $payment_method->card->country,
                "verification_check" => $payment_method->card->checks->cvc_check,
            ]);

            // run a job to check and set default card
            if ($request->default_card) {
                event(new PaymentMethods($payment_method));
            }

            return $payment_method;
        } catch (\Exception $e) {
            throw new MarvelException(SOMETHING_WENT_WRONG);
        }
    }

    /**
     * createPaymentCustomer
     *
     * @param  mixed $request
     * @return object
     */
    public function createPaymentCustomer($request)
    {
        try {
            $selected_payment_gateway = strtoupper($request->payment_gateway);

            if (!$this->customerAlreadyExists($request->user()->id, $selected_payment_gateway)) {
                $customer = Payment::createCustomer($request);
                if (in_array($selected_payment_gateway, PaymentGatewayType::getValues())) {
                    PaymentGateway::create([
                        'user_id'      => $request->user()->id,
                        'customer_id'  => $customer['customer_id'],
                        'gateway_name' => $selected_payment_gateway
                    ]);
                }
            } else {
                $customer = PaymentGateway::where('user_id', '=', $request->user()->id)->where('gateway_name', '=', $selected_payment_gateway)->first();
            }
            return $customer;
        } catch (\Exception $e) {
            throw new HttpException(400, SOMETHING_WENT_WRONG);
        }
    }

    /**
     * customerAlreadyExists
     *
     * @param  string $user_id
     * @return boolean
     */
    public function customerAlreadyExists($user_id, $selected_payment_gateway)
    {
        try {
            $customer_exists = false;
            $customer_exists = PaymentGateway::where('user_id', '=', $user_id)->where('gateway_name', '=', $selected_payment_gateway)->exists();
            if ($customer_exists) {
                return true;
            }
            return $customer_exists;
        } catch (\Exception $e) {
            throw $e;
        }
    }

    /**
     * paymentMethodAlreadyExists
     *
     * @param  string $fingerprint
     * @return bool
     */
    public function paymentMethodAlreadyExists($fingerprint)
    {
        try {
            $payment_method_exists = false;
            $payment_method_exists = PaymentMethod::where('fingerprint', '=', $fingerprint)->exists();
            if ($payment_method_exists) {
                return true;
            }
            return $payment_method_exists;
        } catch (\Exception $e) {
            throw $e;
        }
    }

    /**
     * webhookSuccessResponse
     *
     * @param  mixed  $order
     * @param  string $order_status
     * @param  string $payment_status
     * @return void
     */
    public function webhookSuccessResponse($order, $order_status, $payment_status)
    {
        $order->order_status = $order_status;
        $order->payment_status = $payment_status;
        $order->save();

        if ($payment_status === PaymentStatus::SUCCESS) {
            $this->ensurePurchasesForOrder($order);
            $this->ensureDigitalFilesForOrder($order);
        }
        
        // Загружаем дочерние заказы, если они не загружены
        if (!$order->relationLoaded('children')) {
            $order->load('children');
        }
        
        // Обновляем статусы дочерних заказов
        if ($order->children && $order->children->count() > 0) {
            \Log::info('PaymentTrait::webhookSuccessResponse - Обновляем дочерние заказы', [
                'parent_order_id' => $order->id,
                'parent_tracking_number' => $order->tracking_number,
                'children_count' => $order->children->count(),
                'new_order_status' => $order_status,
                'new_payment_status' => $payment_status
            ]);
            
            foreach ($order->children as $child_order) {
                $child_order->order_status = $order_status;
                $child_order->payment_status = $payment_status;
                $child_order->save();

                if ($payment_status === PaymentStatus::SUCCESS) {
                    $this->ensurePurchasesForOrder($child_order);
                    $this->ensureDigitalFilesForOrder($child_order);
                }
                
                \Log::info('PaymentTrait::webhookSuccessResponse - Дочерний заказ обновлен', [
                    'child_order_id' => $child_order->id,
                    'child_tracking_number' => $child_order->tracking_number,
                    'shop_id' => $child_order->shop_id
                ]);
            }
        }

        if ($payment_status === PaymentStatus::SUCCESS) {
            app(DigitalOrderFulfillmentService::class)->fulfillPaidOrderTree($order->fresh());
        }
    }

    /**
     * Для кастомного сценария оплаты создаём доступы к цифровым файлам после успешной оплаты.
     * Метод идемпотентный: не дублирует already-created записи OrderedFile.
     */
    private function ensureDigitalFilesForOrder(Order $order): void
    {
        if (!$order->customer_id) {
            return;
        }

        $order->loadMissing('products');

        foreach ($order->products as $orderedProduct) {
            $quantity = (int) ($orderedProduct->pivot->order_quantity ?? 1);
            $variationOptionId = $orderedProduct->pivot->variation_option_id ?? null;
            $digitalFileId = null;

            if ($variationOptionId) {
                $variation = Variation::with('digital_file')->find($variationOptionId);
                if ($variation && $variation->is_digital && $variation->digital_file) {
                    $digitalFileId = $variation->digital_file->id;
                }
            } else {
                $product = Product::with('digital_file')->find($orderedProduct->id);
                if ($product && $product->is_digital && $product->digital_file) {
                    $digitalFileId = $product->digital_file->id;
                }
            }

            if (!$digitalFileId) {
                continue;
            }

            $existingCount = OrderedFile::where('tracking_number', $order->tracking_number)
                ->where('customer_id', $order->customer_id)
                ->where('digital_file_id', $digitalFileId)
                ->count();

            $missingCount = max(0, $quantity - $existingCount);
            for ($i = 0; $i < $missingCount; $i++) {
                OrderedFile::create([
                    'purchase_key' => Str::random(16),
                    'digital_file_id' => $digitalFileId,
                    'customer_id' => $order->customer_id,
                    'tracking_number' => $order->tracking_number,
                ]);
            }
        }
    }

    private function ensurePurchasesForOrder(Order $order): void
    {
        if (!$order->customer_id) {
            return;
        }

        $order->loadMissing('products');

        foreach ($order->products as $orderedProduct) {
            Purchase::firstOrCreate([
                'user_id' => $order->customer_id,
                'product_id' => $orderedProduct->id,
                'order_id' => $order->id,
            ]);
        }
    }
}
