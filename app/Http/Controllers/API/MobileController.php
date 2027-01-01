<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Controllers\APP\Auth as AppAuth;
use App\Models\{User, History, Notif, Network, DataPlan, AdexKey, Setting};
use App\Services\WalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Hash, Validator};
use Illuminate\Support\Str;

class MobileController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:sanctum')->except(['login', 'register']);
        $this->middleware(function ($request, $next) {
            $user = $request->user();
            if (!$user || (int) $user->status !== 1 || !($user->currentAccessToken() instanceof \Laravel\Sanctum\PersonalAccessToken) || !$user->tokenCan('mobile')) {
                return $this->fail('Account or session is unavailable.', 403);
            }
            return $next($request);
        })->except(['login', 'register']);
    }

    private function fail(string $message, int $code = 422)
    {
        return response()->json(['status'=>'fail','msg'=>$message], $code);
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email'=>'nullable|string|max:255','phone'=>'nullable|string|max:20','password'=>'required|string|max:255']);
        $identifier = $data['email'] ?? $data['phone'] ?? '';
        if (!$identifier) return $this->fail('Enter email or phone.');
        $user = User::where('email', $identifier)->orWhere('phone', $identifier)->first();
        if (!$user || !$this->validPassword($data['password'], (string) $user->password)) {
            return $this->fail('Invalid credentials.', 401);
        }
        if ((int) $user->status !== 1) return $this->fail('Account must be active and verified.', 403);
        if (password_needs_rehash($user->password, PASSWORD_DEFAULT)) {
            $user->password = password_hash($data['password'], PASSWORD_DEFAULT);
            $user->save();
        }
        $user->tokens()->where('name','g7-mobile')->delete();
        $token = $user->createToken('g7-mobile', ['mobile'], now()->addHours(12))->plainTextToken;
        return response()->json(['status'=>'success','apiKey'=>$token,'name'=>$user->name,'email'=>$user->email,'phone'=>$user->phone]);
    }

    private function validPassword(string $password, string $stored): bool
    {
        // Migrate legacy password digests only after validating the original password.
        return password_verify($password, $stored)
            || (preg_match('/^[a-f0-9]{32}$/i', $stored) && hash_equals(strtolower($stored), md5($password)))
            || (preg_match('/^[a-f0-9]{10}$/i', $stored) && hash_equals(strtolower($stored), substr(sha1(md5($password)), 3, 10)));
    }

    public function register(Request $request, AppAuth $auth)
    {
        $d = $request->validate(['fname'=>'required|string|max:80','lname'=>'required|string|max:80','email'=>'required|email|max:255','phone'=>'required|digits:11','password'=>'required|string|min:8|max:128','transpin'=>'required|digits:4','referal'=>'nullable|string|max:12']);
        $request->merge(['name'=>trim($d['fname'].' '.$d['lname']), 'username'=>'g7'.Str::lower(Str::random(10)), 'pin'=>$d['transpin'], 'ref'=>$d['referal'] ?? null]);
        $response = $auth->Signup($request);
        $result = $response->getData(true);
        // Never return legacy API keys, PINs, or app tokens from signup.
        return response()->json(['status'=>$result['status'] === 'success' ? 'success' : 'fail', 'msg'=>$result['status'] === 'unverify' ? 'Account created. Complete email verification on the website.' : ($result['message'] ?? 'Account created. Please sign in.')], $response->getStatusCode());
    }

    public function profile(Request $request)
    {
        $u = $request->user();
        $name = preg_split('/\s+/', trim((string)$u->name), 2);
        return response()->json(['status'=>'success','sId'=>$u->id,'sFname'=>$name[0] ?? '', 'sLname'=>$name[1] ?? '',
            'sEmail'=>$u->email,'sPhone'=>$u->phone,'sWallet'=>(float)$u->bal,'sRefWallet'=>(float)$u->refbal,
            'sType'=>match($u->type){'API'=>3,'AGENT'=>2,default=>1},'sRegStatus'=>(int)$u->status,
            'sPinStatus'=>$u->pin !== null ? 1 : 0,'sKycStatus'=>(int)$u->kyc === 1 ? 'verified':'unverified',
            'sReferal'=>$u->username, 'sAccountLimit'=>(float)$u->user_limit,
            'sPalmpayBank'=>$u->palmpay,'sKolomoniBank'=>$u->kolo_moni,'sSafehavenBank'=>$u->safe,
            'accountHolderName'=>$u->name,'whatsapp'=>\App\Models\General::first()?->app_whatsapp]);
    }

    public function balance(Request $request)
    {
        return response()->json(['status'=>'success','balance'=>(float)$request->user()->bal]);
    }

    public function history(Request $request)
    {
        $rows = History::where('user_id',$request->user()->id)->orderByDesc('id')->limit(200)->get()->map(fn($h)=>[
            'tId'=>$h->id,'transref'=>$h->transid,'servicename'=>$h->role === 'credit' ? 'Wallet credit' : ucfirst((string)$h->role),
            'servicedesc'=>$h->message,'amount'=>(string)$h->amount,'status'=>match((int)$h->plan_status){1=>0,2=>1,default=>5},
            'oldbal'=>(string)$h->oldbal,'newbal'=>(string)$h->newbal,'date'=>$h->adex_date,'profit'=>'0']);
        return response()->json(['status'=>'success','data'=>$rows]);
    }

    public function notifications(Request $request)
    {
        $rows = Notif::where('user_id',$request->user()->id)->orderByDesc('id')->limit(100)->get()->map(fn($n)=>[
            'msgId'=>$n->id,'subject'=>$n->title,'message'=>$n->message,'dPosted'=>$n->date,'msgfor'=>$n->user_id]);
        return response()->json(['status'=>'success','data'=>$rows]);
    }

    public function generateAccount(Request $request, WalletService $wallets)
    {
        $u = $request->user();
        if ((int)$u->kyc !== 1) return $this->fail('Complete identity verification before opening a permanent account.');
        $wallets->generateAccount($u);
        $u->refresh();
        if (!$u->safe && !$u->palmpay && !$u->kolo_moni) return $this->fail('Bank account generation is unavailable. Contact support.', 503);
        return $this->profile($request);
    }

    public function verifyPin(Request $request)
    {
        $pin = (string)$request->input('pin','');
        $stored = (string)$request->user()->pin;
        if (!preg_match('/^\d{4}$/D',$pin) || !$stored || !hash_equals(str_pad($stored,4,'0',STR_PAD_LEFT),$pin)) {
            return $this->fail('Incorrect transaction PIN.', 403);
        }
        return response()->json(['status'=>'success']);
    }

    public function transfer(Request $request)
    {
        $data = $request->validate(['recipient'=>'required|string|max:255','amount'=>'required|numeric|decimal:0,2|min:100|max:1000000','pin'=>'required|digits:4','ref'=>'required|string|max:100|regex:/^[a-zA-Z0-9_-]+$/']);
        $pin = $this->verifyPin($request);
        if ($pin->getStatusCode() !== 200) return $pin;
        $sender = $request->user();
        $receiver = User::where('status',1)->where(fn($q)=>$q->where('email',$data['recipient'])->orWhere('phone',$data['recipient']))->first();
        if (!$receiver || $receiver->id === $sender->id) return $this->fail('Recipient is unavailable.');
        if ((int)$sender->kyc !== 1 || (int)$receiver->kyc !== 1) return $this->fail('Both accounts must be identity verified.',403);
        $ref = 'P2P-'.substr(hash('sha256',$sender->id.':'.$data['ref']),0,32);
        $amount = round((float)$data['amount'],2);
        $fee = 50.00; // Existing app advertised fee; keep this contract consistent.
        return DB::transaction(function() use($sender,$receiver,$amount,$fee,$ref,$data) {
            $accounts = User::whereIn('id',[$sender->id,$receiver->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $a = $accounts[$sender->id]; $b = $accounts[$receiver->id];
            if ((int)$a->status !== 1 || (int)$b->status !== 1 || (int)$a->kyc !== 1 || (int)$b->kyc !== 1 || !$a->pin ||
                !hash_equals(str_pad((string)$a->pin,4,'0',STR_PAD_LEFT),(string)$data['pin'])) return $this->fail('Accounts or PIN unavailable.',403);
            $existing = History::where('user_id',$a->id)->where('transid',$ref)->first();
            if ($existing) return response()->json(['status'=>'success','msg'=>'Transfer already recorded.','reference'=>$ref]);
            $total = $amount+$fee;
            if ((float)$a->bal < $total) return $this->fail('Insufficient balance including fees.');
            $today = History::where('user_id',$a->id)->where('role','wallet_transfer')->whereDate('created_at',now()->toDateString())->sum('amount');
            if ($today+$total > (float)$a->withdrawal_limit) return $this->fail('Daily transfer limit exceeded.');
            $oldA=(float)$a->bal; $oldB=(float)$b->bal;
            $a->update(['bal'=>round($oldA-$total,2)]);
            $b->update(['bal'=>round($oldB+$amount,2)]);
            History::create(['username'=>$a->username,'user_id'=>$a->id,'amount'=>$total,'message'=>'Wallet transfer to '.$b->username.' including fee','oldbal'=>$oldA,'newbal'=>$a->bal,'adex_date'=>now(),'plan_status'=>1,'transid'=>$ref,'role'=>'wallet_transfer','my_trans_id'=>$ref]);
            History::create(['username'=>$b->username,'user_id'=>$b->id,'amount'=>$amount,'message'=>'Wallet transfer from '.$a->username,'oldbal'=>$oldB,'newbal'=>$b->bal,'adex_date'=>now(),'plan_status'=>1,'transid'=>$ref.'-IN','role'=>'credit','my_trans_id'=>$ref.'-IN']);
            return response()->json(['status'=>'success','msg'=>'Transfer completed.','reference'=>$ref,'charges'=>$fee]);
        },3);
    }

    public function dataPlans(Request $request)
    {
        $q = DataPlan::where('plan_status',1);
        if ($request->filled('network')) $q->where('network',$request->input('network'));
        $plans = $q->orderBy('id')->limit(1000)->get()->map(fn($p)=>[
            'planId'=>$p->id,'planid'=>(string)$p->plan_id,'network'=>$p->network,'name'=>trim($p->plan_name.' '.$p->plan_size),
            'price'=>(string)$p->smart,'userprice'=>(string)$p->smart,'agentprice'=>(string)$p->agent,'vendorprice'=>(string)$p->api,'type'=>$p->plan_type,'day'=>$p->plan_day]);
        return response()->json(['status'=>'success','data'=>$plans]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['status'=>'success']);
    }

    public function withdraw(Request $request, WithdrawalController $controller)
    {
        $pin = $this->verifyPin($request);
        if ($pin->getStatusCode() !== 200) return $pin;
        $request->merge(['bank'=>$request->input('bankName')]);
        return $controller->Transfer($request);
    }

    public function verifyBank(Request $request, WithdrawalController $controller)
    {
        return $controller->verifyRecipient($request);
    }
}
