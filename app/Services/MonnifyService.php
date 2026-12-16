<?php

namespace App\Services;

use App\Models\SchoolBankAccount;
use App\Models\SchoolSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MonnifyService
{
    private string $apiKey;
    private string $secretKey;
    private string $contractCode;
    private string $baseUrl;

    public function __construct()
    {
        $this->apiKey = (string) config('services.monnify.api_key', env('MONNIFY_API_KEY', 'MK_TEST_CWU5N946WH'));
        $this->secretKey = (string) config('services.monnify.secret_key', env('MONNIFY_SECRET_KEY', 'J7RR1GJEWV01RRP4YQ3GTH0487AZ80KX'));
        $this->contractCode = (string) config('services.monnify.contract_code', env('MONNIFY_CONTRACT_CODE', '6684134658'));
        $this->baseUrl = rtrim((string) config('services.monnify.base_url', env('MONNIFY_BASE_URL', 'https://sandbox.monnify.com')), '/');
    }

    /**
     * Get or generate a cached Monnify JWT access token.
     */
    public function getAccessToken(): string
    {
        return Cache::remember('monnify_access_token', 3000, function () {
            $authString = base64_encode("{$this->apiKey}:{$this->secretKey}");

            $response = Http::withHeaders([
                'Authorization' => "Basic {$authString}",
                'Content-Type' => 'application/json',
            ])->post("{$this->baseUrl}/api/v1/auth/login");

            if (! $response->successful() || ! $response->json('requestSuccessful')) {
                $errorMsg = $response->json('responseMessage') ?? 'Failed to authenticate with Monnify.';
                Log::error('Monnify Auth Error', ['status' => $response->status(), 'body' => $response->body()]);
                throw new RuntimeException("Monnify authentication failed: {$errorMsg}");
            }

            $token = $response->json('responseBody.accessToken');
            if (! $token) {
                throw new RuntimeException('Monnify did not return a valid access token.');
            }

            return $token;
        });
    }

    /**
     * Get list of commercial banks supported by Monnify.
     */
    public function getBanks(): array
    {
        $token = $this->getAccessToken();

        return Cache::remember('monnify_banks_list', 86400, function () use ($token) {
            $response = Http::withToken($token)
                ->get("{$this->baseUrl}/api/v1/banks");

            if (! $response->successful() || ! $response->json('requestSuccessful')) {
                Log::warning('Could not fetch Monnify banks', ['body' => $response->body()]);
                return [];
            }

            return $response->json('responseBody') ?: [];
        });
    }

    /**
     * Resolve destination bank code to match Monnify's bank code dictionary.
     */
    public function resolveMonnifyBankCode(string $bankCode, ?string $bankName = null): string
    {
        $banks = $this->getBanks();
        $cleanCode = trim($bankCode);

        // 1. Direct code match
        foreach ($banks as $b) {
            if (($b['code'] ?? '') === $cleanCode) {
                return $cleanCode;
            }
        }

        // 2. Common aliases between Paystack and Monnify
        $knownAliases = [
            '999991' => '100033', // PalmPay
            '100033' => '100033',
            '999992' => '999992', // OPay
            '090267' => '090267', // Kuda
            '50211'  => '50211',
            '011'    => '011',    // First Bank
            '058'    => '058',    // GTBank
            '057'    => '057',    // Zenith
            '033'    => '033',    // UBA
            '044'    => '044',    // Access
        ];

        if (isset($knownAliases[$cleanCode])) {
            return $knownAliases[$cleanCode];
        }

        // 3. Match by name if provided
        if ($bankName) {
            $normalizedName = strtolower((string) preg_replace('/[^a-z0-9]/', '', $bankName));
            foreach ($banks as $b) {
                $bNorm = strtolower((string) preg_replace('/[^a-z0-9]/', '', $b['name'] ?? ''));
                if ($bNorm && (str_contains($bNorm, $normalizedName) || str_contains($normalizedName, $bNorm))) {
                    return (string) ($b['code'] ?? $cleanCode);
                }
            }
        }

        return $cleanCode;
    }

    /**
     * Create or update a Monnify subaccount for a school.
     * This registers the school's bank account with Monnify for instant split settlement.
     */
    public function createOrUpdateSubaccount(
        int $schoolId,
        string $accountNumber,
        string $bankCode,
        string $accountName,
        ?string $email = null,
        float $splitPercentage = 100.0
    ): string {
        $token = $this->getAccessToken();
        $school = SchoolSetting::find($schoolId);
        $schoolEmail = $email ?: ($school?->email ?: "school{$schoolId}@schoolprofit.ng");
        $schoolName = $accountName ?: ($school?->school_name ?: "School #{$schoolId}");
        $resolvedBankCode = $this->resolveMonnifyBankCode($bankCode, $accountName);

        $payload = [
            [
                'currencyCode' => 'NGN',
                'accountNumber' => trim($accountNumber),
                'bankCode' => $resolvedBankCode,
                'name' => mb_substr(trim($schoolName), 0, 100),
                'email' => trim($schoolEmail),
                'defaultSplitPercentage' => (float) max(0, min(100, $splitPercentage)),
            ],
        ];

        Log::info('Creating Monnify subaccount', ['school_id' => $schoolId, 'payload' => $payload]);

        $response = Http::withToken($token)
            ->post("{$this->baseUrl}/api/v1/sub-accounts", $payload);

        if (! $response->successful() || ! $response->json('requestSuccessful')) {
            $errorMsg = $response->json('responseMessage') ?? 'Failed to register subaccount on Monnify.';

            // Auto-recovery: If subaccount already exists on Monnify, fetch existing subaccounts and match
            if (str_contains(strtolower($errorMsg), 'already exists')) {
                try {
                    $existingRes = Http::withToken($token)->get("{$this->baseUrl}/api/v1/sub-accounts");
                    if ($existingRes->successful()) {
                        $list = $existingRes->json('responseBody') ?: [];
                        foreach ($list as $item) {
                            if (($item['accountNumber'] ?? '') === trim($accountNumber)) {
                                Log::info('Resolved existing Monnify subaccount code', ['account' => $accountNumber, 'code' => $item['subAccountCode']]);
                                return (string) $item['subAccountCode'];
                            }
                        }
                    }
                } catch (\Throwable $subFetchErr) {
                    Log::warning('Error fetching existing Monnify subaccounts: ' . $subFetchErr->getMessage());
                }
            }

            Log::error('Monnify Subaccount Creation Error', [
                'status' => $response->status(),
                'body' => $response->body(),
                'payload' => $payload,
            ]);
            throw new RuntimeException("Monnify Subaccount Error: {$errorMsg}");
        }

        $body = $response->json('responseBody');
        $first = is_array($body) && isset($body[0]) ? $body[0] : null;
        $subaccountCode = $first['subAccountCode'] ?? null;

        if (! $subaccountCode) {
            throw new RuntimeException('Monnify created the subaccount but did not return a subAccountCode.');
        }

        return $subaccountCode;
    }

    /**
     * Generate a dynamic or dedicated Monnify Virtual Account for fee payment.
     * Displays branded account name: [Company Prefix] / [School Name] - [Child Name]
     */
    public function generateVirtualAccount(array $params): array
    {
        $token = $this->getAccessToken();
        $prefix = (string) config('services.monnify.account_prefix', env('MONNIFY_ACCOUNT_PREFIX', config('app.name', 'SchoolProfit')));
        $schoolName = trim((string) ($params['school_name'] ?? 'School'));
        $studentName = trim((string) ($params['student_name'] ?? 'Student'));
        $accountName = "{$prefix} / {$schoolName} - {$studentName}";
        $reference = (string) ($params['reference'] ?? ('gq_mon_' . uniqid()));
        $amount = round((float) ($params['amount'] ?? 0), 2);
        $email = trim((string) ($params['email'] ?? 'parent@schoolprofit.ng'));
        $subaccountCode = $params['subaccount_code'] ?? null;
        $splitPercentage = (float) ($params['split_percentage'] ?? 100.0);

        // Also initialize transaction to get a complementary checkout URL for card / USSD
        $checkoutUrl = null;
        $transactionReference = null;
        try {
            $initTx = $this->initializeTransaction([
                'amount' => $amount,
                'customer_name' => mb_substr($accountName, 0, 100),
                'customer_email' => $email,
                'payment_reference' => $reference,
                'payment_description' => "Tuition payment for {$studentName}",
                'redirect_url' => $params['callback_url'] ?? url('/pay-fees'),
                'subaccount_code' => $subaccountCode,
                'split_percentage' => $splitPercentage,
            ]);
            $checkoutUrl = $initTx['checkout_url'] ?? null;
            $transactionReference = $initTx['transaction_reference'] ?? null;
        } catch (\Throwable $initErr) {
            Log::warning('Monnify initTransaction error during virtual account generation: ' . $initErr->getMessage());
        }

        // 1. Primary: Reserved Account API (Multi-bank virtual account with subaccount split config)
        try {
            $reservedPayload = [
                'accountReference' => $reference,
                'accountName' => mb_substr($accountName, 0, 100),
                'currencyCode' => 'NGN',
                'contractCode' => $this->contractCode,
                'customerEmail' => $email,
                'customerName' => mb_substr($studentName, 0, 100),
                'getAllAvailableBanks' => true,
            ];

            if (! empty($subaccountCode)) {
                $reservedPayload['incomeSplitConfig'] = [
                    [
                        'subAccountCode' => $subaccountCode,
                        'feePercentage' => 0,
                        'splitPercentage' => $splitPercentage,
                    ],
                ];
            }

            $response = Http::withToken($token)
                ->timeout(20)
                ->post("{$this->baseUrl}/api/v2/bank-transfer/reserved-accounts", $reservedPayload);

            if ($response->successful() && $response->json('requestSuccessful')) {
                $body = $response->json('responseBody') ?? [];
                $accounts = $body['accounts'] ?? [];

                if (! empty($accounts)) {
                    $first = $accounts[0];
                    $allAccounts = array_map(function ($acc) use ($accountName) {
                        return [
                            'bank_name' => $acc['bankName'] ?? 'Partner Bank',
                            'bank_code' => $acc['bankCode'] ?? '',
                            'account_number' => (string) ($acc['accountNumber'] ?? ''),
                            'account_name' => $acc['accountName'] ?: $accountName,
                        ];
                    }, $accounts);

                    return [
                        'status' => true,
                        'gateway' => 'monnify',
                        'account_number' => (string) ($first['accountNumber'] ?? ''),
                        'bank_name' => (string) ($first['bankName'] ?? 'Wema Bank'),
                        'bank_code' => (string) ($first['bankCode'] ?? ''),
                        'account_name' => $accountName,
                        'reference' => $reference,
                        'transaction_reference' => $transactionReference,
                        'reservation_reference' => $body['reservationReference'] ?? null,
                        'amount' => $amount,
                        'expires_at' => now()->addHours(24)->toIso8601String(),
                        'all_accounts' => $allAccounts,
                        'checkout_url' => $checkoutUrl,
                        'raw_response' => $body,
                    ];
                }
            }
        } catch (\Throwable $resErr) {
            Log::warning('Monnify reserved accounts API warning: ' . $resErr->getMessage());
        }

        // 2. Fallback: Dynamic Virtual Account via init-payment if transactionReference is available
        if ($transactionReference) {
            try {
                $initPayRes = Http::withToken($token)
                    ->timeout(15)
                    ->post("{$this->baseUrl}/api/v1/merchant/bank-transfer/init-payment", [
                        'transactionReference' => $transactionReference,
                        'bankCode' => '035',
                    ]);

                if ($initPayRes->successful() && $initPayRes->json('requestSuccessful')) {
                    $resBody = $initPayRes->json('responseBody') ?? [];
                    if (! empty($resBody['accountNumber'])) {
                        return [
                            'status' => true,
                            'gateway' => 'monnify',
                            'account_number' => (string) $resBody['accountNumber'],
                            'bank_name' => (string) ($resBody['bankName'] ?? 'Sterling Bank'),
                            'bank_code' => (string) ($resBody['bankCode'] ?? '232'),
                            'account_name' => $accountName,
                            'reference' => $reference,
                            'transaction_reference' => $transactionReference,
                            'amount' => $amount,
                            'expires_at' => $resBody['expiresOn'] ?? now()->addMinutes(40)->toIso8601String(),
                            'ussd_code' => $resBody['ussdPayment'] ?? null,
                            'all_accounts' => [
                                [
                                    'bank_name' => $resBody['bankName'] ?? 'Sterling Bank',
                                    'bank_code' => $resBody['bankCode'] ?? '232',
                                    'account_number' => (string) $resBody['accountNumber'],
                                    'account_name' => $accountName,
                                ],
                            ],
                            'checkout_url' => $checkoutUrl,
                            'raw_response' => $resBody,
                        ];
                    }
                }
            } catch (\Throwable $dynErr) {
                Log::warning('Monnify dynamic init-payment fallback error: ' . $dynErr->getMessage());
            }
        }

        throw new RuntimeException('Unable to generate Monnify virtual account at this time.');
    }

    /**
     * Initialize a transaction with Monnify.
     * Generates a checkoutUrl where parents can pay via Instant Bank Transfer, USSD, or Card.
     */
    public function initializeTransaction(array $params): array
    {
        $token = $this->getAccessToken();

        $amount = round((float) ($params['amount'] ?? 0), 2);
        $paymentReference = (string) ($params['payment_reference'] ?? ('gq_mon_' . uniqid()));
        $customerName = trim((string) ($params['customer_name'] ?? 'Parent / Sponsor'));
        $customerEmail = trim((string) ($params['customer_email'] ?? 'parent@schoolprofit.ng'));
        $paymentDescription = (string) ($params['payment_description'] ?? 'School Fee Payment');
        $redirectUrl = (string) ($params['redirect_url'] ?? url('/pay-fees'));

        $body = [
            'amount' => $amount,
            'customerName' => $customerName,
            'customerEmail' => $customerEmail,
            'paymentReference' => $paymentReference,
            'paymentDescription' => $paymentDescription,
            'currencyCode' => 'NGN',
            'contractCode' => $this->contractCode,
            'redirectUrl' => $redirectUrl,
            'paymentMethods' => ['CARD', 'ACCOUNT_TRANSFER', 'USSD', 'PHONE_NUMBER'],
        ];

        // Attach income split configuration if subaccount code provided
        if (! empty($params['subaccount_code'])) {
            $body['incomeSplitConfig'] = [
                [
                    'subAccountCode' => $params['subaccount_code'],
                    'splitPercentage' => (float) ($params['split_percentage'] ?? 100),
                    'feePercentage' => 0,
                    'feeBearer' => false,
                ],
            ];
        }

        Log::info('Initializing Monnify transaction', ['paymentReference' => $paymentReference, 'amount' => $amount]);

        $response = Http::withToken($token)
            ->post("{$this->baseUrl}/api/v1/merchant/transactions/init-transaction", $body);

        if (! $response->successful() || ! $response->json('requestSuccessful')) {
            $errorMsg = $response->json('responseMessage') ?? 'Unable to initialize Monnify payment.';
            Log::error('Monnify Init Error', ['status' => $response->status(), 'body' => $response->body()]);
            throw new RuntimeException("Monnify payment error: {$errorMsg}");
        }

        $resData = $response->json('responseBody');

        return [
            'status' => true,
            'transaction_reference' => $resData['transactionReference'] ?? null,
            'payment_reference' => $resData['paymentReference'] ?? $paymentReference,
            'checkout_url' => $resData['checkoutUrl'] ?? null,
            'enabled_payment_methods' => $resData['enabledPaymentMethod'] ?? [],
            'raw_response' => $resData,
        ];
    }

    /**
     * Query transaction status on Monnify.
     * Checks both standard transaction query and reserved account transactions.
     */
    public function verifyTransaction(string $paymentReference): array
    {
        $token = $this->getAccessToken();

        // 1. Primary: Merchant transaction query by paymentReference
        try {
            $response = Http::withToken($token)
                ->timeout(15)
                ->get("{$this->baseUrl}/api/v1/merchant/transactions/query", [
                    'paymentReference' => $paymentReference,
                ]);

            if ($response->successful() && $response->json('requestSuccessful')) {
                $data = $response->json('responseBody') ?? [];
                $paymentStatus = strtoupper((string) ($data['paymentStatus'] ?? 'PENDING'));

                if ($paymentStatus === 'PAID') {
                    return [
                        'is_paid' => true,
                        'status' => 'paid',
                        'payment_reference' => $data['paymentReference'] ?? $paymentReference,
                        'transaction_reference' => $data['transactionReference'] ?? null,
                        'amount_paid' => (float) ($data['amountPaid'] ?? 0),
                        'total_payable' => (float) ($data['totalPayable'] ?? 0),
                        'settlement_amount' => (float) ($data['settlementAmount'] ?? 0),
                        'payment_method' => $data['paymentMethod'] ?? 'ACCOUNT_TRANSFER',
                        'paid_on' => $data['paidOn'] ?? null,
                        'raw_response' => $data,
                    ];
                }
            }
        } catch (\Throwable $e) {
            Log::info("Monnify merchant transaction query note for {$paymentReference}: " . $e->getMessage());
        }

        // 2. Secondary: Query Reserved Account transactions by accountReference
        try {
            $resTxResponse = Http::withToken($token)
                ->timeout(15)
                ->get("{$this->baseUrl}/api/v1/bank-transfer/reserved-accounts/transactions", [
                    'accountReference' => $paymentReference,
                ]);

            if ($resTxResponse->successful() && $resTxResponse->json('requestSuccessful')) {
                $content = $resTxResponse->json('responseBody.content') ?: [];
                if (! empty($content)) {
                    $latest = $content[0];
                    $resStatus = strtoupper((string) ($latest['paymentStatus'] ?? 'PAID'));
                    if (in_array($resStatus, ['PAID', 'SUCCESS', 'COMPLETED'])) {
                        return [
                            'is_paid' => true,
                            'status' => 'paid',
                            'payment_reference' => $paymentReference,
                            'transaction_reference' => $latest['transactionReference'] ?? null,
                            'amount_paid' => (float) ($latest['amountPaid'] ?? $latest['amount'] ?? 0),
                            'total_payable' => (float) ($latest['totalPayable'] ?? $latest['amount'] ?? 0),
                            'settlement_amount' => (float) ($latest['settlementAmount'] ?? $latest['amount'] ?? 0),
                            'payment_method' => 'ACCOUNT_TRANSFER',
                            'paid_on' => $latest['paidOn'] ?? $latest['createdOn'] ?? null,
                            'raw_response' => $latest,
                        ];
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::info("Monnify reserved transactions query note for {$paymentReference}: " . $e->getMessage());
        }

        return [
            'is_paid' => false,
            'status' => 'pending',
            'payment_reference' => $paymentReference,
            'transaction_reference' => null,
            'amount_paid' => 0,
            'total_payable' => 0,
            'settlement_amount' => 0,
            'payment_method' => 'ACCOUNT_TRANSFER',
            'paid_on' => null,
            'raw_response' => [],
        ];
    }

    /**
     * Verify Monnify webhook signature using SHA512 hash.
     */
    public function validateWebhookSignature(string $rawPayload, ?string $receivedSignature): bool
    {
        if (empty($receivedSignature)) {
            return false;
        }

        $computedHash = hash_hmac('sha512', $rawPayload, $this->secretKey);

        return hash_equals($computedHash, $receivedSignature);
    }
}
