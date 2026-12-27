<?php

namespace Azuriom\Plugin\Shop\Payment\Method;

use Azuriom\Plugin\Shop\Cart\Cart;
use Azuriom\Plugin\Shop\Models\Payment;
use Azuriom\Plugin\Shop\Payment\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PayPalMethod extends PaymentMethod
{
    /**
     * The payment method id name.
     *
     * @var string
     */
    protected $id = 'paypal';

    /**
     * The payment method display name.
     *
     * @var string
     */
    protected $name = 'PayPal';

    public function startPayment(Cart $cart, float $amount, string $currency)
    {
        $payment = $this->createPayment($cart, $amount, $currency);

        $attributes = [
            'cmd' => '_xclick',
            'charset' => 'utf-8',
            'business' => $this->gateway->data['email'],
            'amount' => $amount,
            'currency_code' => $currency,
            'item_name' => $this->getPurchaseDescription($payment),
            'quantity' => 1,
            'no_shipping' => 1,
            'no_note' => 1,
            'return' => route('shop.payments.success', $this->id),
            'cancel_return' => route('shop.cart.index'),
            'notify_url' => route('shop.payments.notification', $this->id),
            'custom' => $payment->id,
            'bn' => 'Azuriom',
        ];

        return redirect()->away('https://www.paypal.com/cgi-bin/webscr?'.Arr::query($attributes));
    }

    public function notification(Request $request, ?string $paymentId)
    {
        $data = ['cmd' => '_notify-validate'] + $request->all();

        $response = Http::asForm()->post('https://ipnpb.paypal.com/cgi-bin/webscr', $data);

        if (! $response->ok() || $response->body() !== 'VERIFIED') {
            return response()->json('Invalid response from PayPal', 401);
        }

        $transactionId = $request->input('txn_id');
        $receiverEmail = $request->input('receiver_email');
        $email = $this->gateway->data['email'] ?? '';

        if ($receiverEmail === null || Str::lower($receiverEmail) !== Str::lower($email)) {
            logger()->warning('[Shop] PayPal receiver mismatch.', [
                'txn_id' => $transactionId,
                'expected' => is_string($email) ? $email : null,
                'received' => $receiverEmail,
            ]);

            return response()->noContent();
        }

        if (blank($transactionId)) {
            return response()->noContent();
        }

        $status = $request->input('payment_status');

        return match ($status) {
            'Refunded', 'Reversed' => $this->handleRefund($request, $status),
            'Pending', 'Completed' => $this->handlePayment($request, $status, $transactionId),
            'Expired', 'Denied', 'Failed', 'Voided' => $this->handleUnsuccessfulPayment($request, $status, $transactionId),
            default => response()->noContent(),
        };
    }

    private function handleRefund(Request $request, string $status)
    {
        $parentId = $request->input('parent_txn_id');
        $paymentId = $request->input('custom');

        // PayPal can omit the shop payment ID on reversals
        if ($parentId === null || ($status === 'Refunded' && blank($paymentId))) {
            return response()->noContent();
        }

        $payment = Payment::completed()->where('gateway_type', $this->id)
            ->firstWhere('transaction_id', $parentId);

        if ($payment?->transaction_id !== $parentId || (filled($paymentId) && $paymentId !== (string) $payment->id)) {
            return response()->noContent();
        }

        return $status === 'Reversed' ? $this->processChargeback($payment) : $this->processRefund($payment);
    }

    private function findPendingPayment(Request $request): ?Payment
    {
        $paymentId = $request->input('custom');

        return Payment::pending()->where('gateway_type', $this->id)->find($paymentId);
    }

    private function handlePayment(Request $request, string $status, string $transactionId)
    {
        $payment = $this->findPendingPayment($request);

        if ($payment === null
            || ($payment->transaction_id !== null && $payment->transaction_id !== $transactionId)) {
            return response()->noContent();
        }

        $amount = $request->input('mc_gross');
        $currency = $request->input('mc_currency');

        if ($currency !== $payment->currency || $amount < $payment->price) {
            logger()->warning('[Shop] Invalid PayPal amount or currency.', [
                'txn_id' => $transactionId,
                'amount' => $amount,
                'currency' => $currency,
            ]);

            return response()->noContent();
        }

        if (Payment::where('gateway_type', $this->id)->where('transaction_id', $transactionId)
            ->whereKeyNot($payment->id)->exists()) {
            return response()->noContent();
        }

        if ($status === 'Pending') {
            $payment->update(['transaction_id' => $transactionId]);
            logger()->info('[Shop] Pending PayPal payment.', ['txn_id' => $transactionId]);

            return response()->noContent();
        }

        return $this->processPayment($payment, $transactionId);
    }

    private function handleUnsuccessfulPayment(Request $request, string $status, string $transactionId)
    {
        $payment = $this->findPendingPayment($request);

        if ($payment?->transaction_id !== $transactionId) {
            return response()->noContent();
        }

        if ($status === 'Expired') {
            Payment::pending()->whereKey($payment->id)->where('gateway_type', $this->id)
                ->where('transaction_id', $transactionId)->update(['status' => 'expired']);

            return response()->noContent();
        }

        return $this->invalidPayment($payment, $transactionId, $status);
    }

    public function view(): string
    {
        return 'shop::admin.gateways.methods.paypal';
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email'],
        ];
    }
}
