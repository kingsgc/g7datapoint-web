<?php
namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\{User, Withdraw, History, AdexKey, KYCProfile, Setting};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Http, Log};
use Illuminate\Support\Str;
use Illuminate\Http\Client\ConnectionException;

class WithdrawalController extends Controller
{
    private function fail(string $message, int $status = 422)
    {
        return response()->json(['status'=>'fail','message'=>$message,'msg'=>$message],$status);
    }

    private function configured()
    {
        $key = AdexKey::first();
        return $key && $key->x_akey && $key->x_skey && $key->x_business_id ? $key : null;
    }

    private function resolveBank(string $bank, string $number, AdexKey $key): ?array
    {
        try {
            $response = Http::connectTimeout(5)->timeout(15)->withToken($key->x_skey)
                ->withHeaders(['api-key'=>$key->x_akey])->acceptJson()
                ->post('https://api.xixapay.com/api/verify/bank', ['bank'=>$bank,'accountNumber'=>$number]);
            if (!$response->successful()) return null;
            $json = $response->json();
            $name = trim((string)($json['AccountName'] ?? ''));
            if (!$name || !empty($json['error']) || in_array(strtolower((string)($json['status'] ?? '')),['fail','failed','error'],true)) return null;
            return ['account_name'=>$name,'bank_name'=>(string)($json['BankName'] ?? $bank)];
        } catch (ConnectionException $e) {
            return null;
        }
    }

    public function verifyRecipient(Request $request)
    {
        $data = $request->validate(['bankName'=>'required|string|max:100','accountNumber'=>'required|digits:10']);
        $key = $this->configured();
        if (!$key) return $this->fail('Bank service unavailable.',503);
        $resolved = $this->resolveBank($data['bankName'], (string)$data['accountNumber'], $key);
        if (!$resolved) return $this->fail('Bank account could not be verified.',422);
        return response()->json(['status'=>'success','data'=>$resolved,'charges'=>max(0,(float)$key->withdrawal_charges)]);
    }

    public function Transfer(Request $request)
    {
        // No credentials, PINs, recipient details, or raw provider payloads in logs.
        $data = $request->validate([
            'accountNumber'=>'required|digits:10','amount'=>'required|numeric|min:50|max:1000000|decimal:0,2',
            'bank'=>'required|string|max:100','accountName'=>'required|string|max:255',
            'narration'=>'nullable|string|max:255','pin'=>'required|digits:4','ref'=>'required|string|max:100|regex:/^[a-zA-Z0-9_-]+$/',
        ]);
        $current = auth()->user();
        if (!$current || (int)$current->status !== 1) return $this->fail('Account is not active.',403);
        if (!$current->pin || !hash_equals(str_pad((string)$current->pin,4,'0',STR_PAD_LEFT),(string)$data['pin'])) return $this->fail('Invalid transaction PIN.',403);
        $key = $this->configured();
        $setting = Setting::first();
        if (!config('services.xixapay.payouts_enabled',false) || !$key || !$setting || (int)$setting->withdraw !== 1) return $this->fail('Withdrawals are unavailable.',503);
        if ((int)$current->kyc !== 1 || !KYCProfile::where('user_id',$current->id)->exists()) return $this->fail('Complete identity verification.',403);
        $amount = round((float)$data['amount'],2);
        $charges = round(max(0,(float)$key->withdrawal_charges),2);
        $total = round($amount+$charges,2);
        // Same user + reference is never submitted twice even after an uncertain response.
        $reference = 'WD-'.hash('sha256',$current->id.':'.$data['ref']);
        $prior = DB::table('xixapay_payout_requests')->where('reference',$reference)->first();
        if ($prior) return $this->existing($prior->withdraw_reference);
        $resolved = $this->resolveBank($data['bank'],(string)$data['accountNumber'],$key);
        if (!$resolved || strcasecmp(trim($data['accountName']),$resolved['account_name']) !== 0)
            return $this->fail('Recipient could not be confirmed. Verify the bank account again.');
        $reserved = DB::transaction(function () use ($current,$data,$reference,$resolved,$amount,$charges,$total) {
            $user = User::where('id',$current->id)->lockForUpdate()->firstOrFail();
            $prior = DB::table('xixapay_payout_requests')->where('reference',$reference)->first();
            if ($prior) return ['existing'=>$prior->withdraw_reference];
            if ((int)$user->status !== 1 || (int)$user->kyc !== 1 ||
                !$user->pin || !hash_equals(str_pad((string)$user->pin,4,'0',STR_PAD_LEFT),(string)$data['pin'])) return ['error'=>'Account or PIN is no longer valid.'];
            if ((float)$user->bal < $total) return ['error'=>'Insufficient balance, including fees.'];
            $today = Withdraw::where('user_id',$user->id)->where('plan_status','!=',2)->whereDate('created_at',now()->toDateString())->sum('amount');
            if ($today+$amount > (float)$user->withdrawal_limit) return ['error'=>'Daily withdrawal limit exceeded.'];
            $transId = (string)Str::uuid();
            $old = (float)$user->bal; $new = round($old-$total,2);
            DB::table('xixapay_payout_requests')->insert(['reference'=>$reference,'user_id'=>$user->id,'withdraw_reference'=>$transId,'created_at'=>now(),'updated_at'=>now()]);
            $user->update(['bal'=>$new]);
            Withdraw::create(['user_id'=>$user->id,'user_email'=>$user->email,'bank_name'=>$resolved['bank_name'],'accountName'=>$resolved['account_name'],
                'accountNumber'=>$data['accountNumber'],'amount'=>$amount,'charges'=>$charges,'narration'=>$data['narration'] ?? 'Bank transfer',
                'plan_status'=>0,'oldbal'=>$old,'newbal'=>$new,'plan_date'=>now(),'transid'=>$transId,'my_trans_id'=>$transId]);
            History::create(['user_id'=>$user->id,'username'=>$user->username,'amount'=>$total,'message'=>'Bank transfer pending: '.$resolved['bank_name'],
                'oldbal'=>$old,'newbal'=>$new,'adex_date'=>now(),'plan_status'=>0,'transid'=>$transId,'my_trans_id'=>$transId,'role'=>'withdrawal']);
            return ['reference'=>$transId];
        },3);
        if (isset($reserved['error'])) return $this->fail($reserved['error']);
        if (isset($reserved['existing'])) return $this->existing($reserved['existing']);
        $transId = $reserved['reference'];
        try {
            // Legacy payout contract: verify the provider's production response and
            // final-status semantics before enabling this service for real money.
            $response = Http::connectTimeout(5)->timeout(30)->withToken($key->x_skey)
                ->withHeaders(['api-key'=>$key->x_akey])->acceptJson()
                ->post('https://api.xixapay.com/api/v1/transfer', [
                    'businessId'=>$key->x_business_id,'amount'=>$amount,'bank'=>$data['bank'],
                    'accountNumber'=>$data['accountNumber'],'narration'=>$data['narration'] ?? ('G7 '.$transId)
                ]);
            $json = $response->json();
            // Do not treat a network timeout, rejection, HTTP success, or accepted
            // response alone as proof a payout did or did not settle.
            $providerRef = is_array($json) ? ($json['transaction_id'] ?? null) : null;
            $final = $response->successful() && is_array($json) && ($json['transaction_status'] ?? '') === 'success' && is_string($providerRef) && $providerRef !== '';
            DB::transaction(function () use ($transId,$final,$providerRef,$response) {
                $record = Withdraw::where('transid',$transId)->lockForUpdate()->firstOrFail();
                if ((int)$record->plan_status !== 0) return;
                $record->update(['plan_status'=>$final ? 1 : 0,'serverResponse'=>json_encode(['provider_reference'=>$providerRef,'http_status'=>$response->status(),'final'=>$final])]);
                if ($final) History::where('transid',$transId)->update(['plan_status'=>1,'message'=>'Bank transfer completed']);
            });
        } catch (\Throwable $e) {
            Log::warning('Payout requires reconciliation',['reference'=>$transId]);
        }
        return $this->existing($transId);
    }

    private function existing(?string $reference)
    {
        $withdraw = Withdraw::where('user_id',auth()->id())->where('transid',$reference)->first();
        if (!$withdraw) return $this->fail('Transfer reference unavailable.',409);
        $status = match((int)$withdraw->plan_status) {1=>'success',2=>'fail',default=>'processing'};
        return response()->json(['status'=>$status,'msg'=>$status === 'processing' ? 'Transfer awaiting confirmation. Do not retry with a new reference.' : ($status === 'success' ? 'Transfer completed.' : 'Transfer failed.'), 'data'=>[
            'transaction_id'=>$withdraw->transid,'amount'=>(float)$withdraw->amount,'charges'=>(float)$withdraw->charges,
            'account_name'=>$withdraw->accountName,'account_number'=>$withdraw->accountNumber,'bank'=>$withdraw->bank_name,
            'balance_after'=>(float)$withdraw->newbal,
        ]], $status === 'processing' ? 202 : 200);
    }
}
