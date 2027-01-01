<?php

namespace App\Services;

use App\Models\User;
use App\Models\WalletFunding;
use App\Models\AdexKey;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
class WalletService
{
    /**
     * Insert a wallet funding record for a user if it doesn't already exist.
     */
    public function insertStock(User $user): void
    {
        if (!WalletFunding::where('user_id', $user->id)->exists()) {
            WalletFunding::create([
                'user_id'  => $user->id,
                'username' => $user->username,
            ]);
        }
    }

    /**
     * Generate a virtual account or initialize account-related services.
     * (Implement your logic here)
     */
    public function generateAccount(User $user): void {
        // Never provision unverified static accounts or use another person's identity.
        if ((int)$user->kyc !== 1) return;
        $kyc = \App\Models\KYCProfile::where('user_id',$user->id)->first();
        $key = AdexKey::first();
        if (!$kyc || !in_array($kyc->request_type,['bvn','nin'],true) ||
            !preg_match('/^\d{11}$/D',(string)$kyc->number) ||
            !$key || !$key->x_akey || !$key->x_skey || !$key->x_business_id) return;
        $mapping = ['20867'=>'palmpay','20987'=>'kolo_moni','29007'=>'safe'];
        $bankCodes = [];
        foreach ($mapping as $code=>$attribute) if (!$user->$attribute) $bankCodes[] = (string)$code;
        if (!$bankCodes) return;
        try {
            $response = Http::connectTimeout(5)->timeout(20)->withToken($key->x_skey)
                ->withHeaders(['api-key'=>$key->x_akey])->acceptJson()
                ->post('https://api.xixapay.com/api/v1/createVirtualAccount', [
                    'name'=>$user->name, 'email'=>$user->email, 'phoneNumber'=>$user->phone,
                    'bankCode'=>$bankCodes, 'businessId'=>$key->x_business_id,'accountType'=>'static',
                    'id_type'=>$kyc->request_type,'id_number'=>(string)$kyc->number,
                ]);
            if (!$response->successful()) return;
            $accounts = $response->json('bankAccounts');
            if (!is_array($accounts)) return;
            foreach ($accounts as $bank) {
                $attribute = $mapping[(string)($bank['bankCode'] ?? '')] ?? null;
                $number = (string)($bank['accountNumber'] ?? '');
                if ($attribute && preg_match('/^\d{10}$/D',$number) && !$user->$attribute) {
                    $user->$attribute = $number;
                }
            }
            $user->save();
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            Log::warning('Xixapay account provisioning unavailable', ['user_id'=>$user->id]);
        }
        // Legacy Monnify provisioning is disabled here pending a separate KYC-safe repair.
    }

    /**
     * Generate (or top-up) a user's Monnify reserved bank accounts (Wema/Rolex/Sterlen).
     */
    private function generateMonnifyAccount(User $user): void
    {
        $setting = Setting::first();
        if (!$setting || (int) $setting->monnify_atm !== 1) {
            return;
        }

        if (!is_null($user->wema) && !is_null($user->rolex) && !is_null($user->sterlen)) {
            return;
        }

        $adexKey = AdexKey::first();
        if (!$adexKey || empty($adexKey->mon_app_key) || empty($adexKey->mon_sk_key)) {
            return;
        }

        $accessToken = $this->getMonnifyAccessToken($adexKey);
        if (!$accessToken) {
            return;
        }

        $preferredBanks = [];
        if (is_null($user->wema)) {
            $preferredBanks[] = '035';
        }
        if (is_null($user->rolex)) {
            $preferredBanks[] = '50515';
        }
        if (is_null($user->sterlen)) {
            $preferredBanks[] = '232';
        }

        $headers = [
            'Authorization' => "Bearer $accessToken",
            'Content-Type' => 'application/json',
        ];

        if (is_null($user->monify_ref)) {
            $ref = $this->generateMonnifyReference();

            $response = Http::withHeaders($headers)->post('https://api.monnify.com/api/v2/bank-transfer/reserved-accounts', [
                'accountReference' => $ref,
                'accountName' => $user->username,
                'currencyCode' => 'NGN',
                'contractCode' => $adexKey->mon_con_num,
                'customerEmail' => $user->email,
                'bvn' => $adexKey->mon_bvn,
                'customerName' => $user->username,
                'getAllAvailableBanks' => false,
                'preferredBanks' => $preferredBanks,
            ]);
            $value = $response->json();

            if (!($value['requestSuccessful'] ?? false)) {
                Log::warning('Monnify reserved account creation failed', [
                    'user_id' => $user->id,
                    'response' => $value,
                ]);
                return;
            }

            $this->applyMonnifyAccounts($user, $value['responseBody']['accounts'] ?? []);
            $user->autofund = 'ACTIVE';
            $user->monify_ref = $ref;
            $user->save();
            return;
        }

        $url = 'https://api.monnify.com/api/v1/bank-transfer/reserved-accounts/add-linked-accounts/' . $user->monify_ref;

        $response = Http::withHeaders($headers)->put($url, [
            'getAllAvailableBanks' => false,
            'preferredBanks' => $preferredBanks,
        ]);
        $value = $response->json();

        if (!($value['requestSuccessful'] ?? false)) {
            Log::warning('Monnify linked account creation failed', [
                'user_id' => $user->id,
                'monify_ref' => $user->monify_ref,
                'response' => $value,
            ]);
            return;
        }

        $this->applyMonnifyAccounts($user, $value['responseBody']['accounts'] ?? []);
        $user->save();
    }

    /**
     * Map Monnify's reserved-account response onto the user's bank fields.
     * Fields absent from the response are left untouched (preserves existing values).
     */
    // private function applyMonnifyAccounts(User $user, array $accounts): void
    // {
    //     foreach ($accounts as $account) {
    //         switch ($account['bankCode'] ?? null) {
    //             case '035':
    //                 $user->wema = $account['accountNumber'];
    //                 break;
    //             case '50515':
    //                 $user->rolex = $account['accountNumber'];
    //                 break;
    //             case '232':
    //                 $user->sterlen = $account['accountNumber'];
    //                 break;
    //         }
    //     }
    // }

    // private function getMonnifyAccessToken(AdexKey $adexKey): ?string
    // {
    //     $base64 = base64_encode("{$adexKey->mon_app_key}:{$adexKey->mon_sk_key}");

    //     $response = Http::withHeaders([
    //         'Authorization' => "Basic $base64",
    //     ])->post('https://api.monnify.com/api/v1/auth/login');
    //     $result = $response->json();

    //     return $result['responseBody']['accessToken'] ?? null;
    // }

    // private function generateMonnifyReference(): string
    // {
    //     $code = random_int(100000, 999999);
    //     $rand = random_int(1000, 9999);
    //     $appName = config('app.name');

    //     return "|{$appName}|MONNIFY|{$code}|adex-dev-{$rand}";
    // }
}
