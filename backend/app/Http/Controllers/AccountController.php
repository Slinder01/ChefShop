<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Mail\SubscriptionConfirmed;
use App\Services\Catalog;
use App\Services\Records;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class AccountController
{
    public function bootstrap(Request $r): JsonResponse
    {
        if (!$r->session()->has('guest_order_owner')) {
            $r->session()->put('guest_order_owner','guest:'.Str::uuid());
        }
        $theme = $r->cookie('chefshop_theme') === 'light' ? 'light' : 'dark';
        $consent = $r->cookie('chefshop_preferences');
        if (!$r->hasCookie('chefshop_theme')) { Cookie::queue('chefshop_theme',$theme,525600); }
        if (!in_array($consent,['essential','all','unset'],true)) {
            $consent = 'unset';
            Cookie::queue('chefshop_preferences',$consent,525600);
        }
        return response()->json(['user'=>$r->user()?->profile(),'products'=>Catalog::all(),'data'=>Records::state($r),
            'theme'=>$theme,'preferences'=>$consent === 'unset' ? null : $consent]);
    }

    public function preferences(Request $r): array
    {
        $data = $r->validate(['theme'=>'sometimes|required|in:dark,light','preferences'=>'sometimes|required|in:essential,all']);
        foreach ($data as $key=>$value) { Cookie::queue('chefshop_'.$key,$value,525600); }
        return ['message'=>'Preferences saved.'];
    }

    public function register(Request $r): JsonResponse
    {
        $r->merge(['username'=>Str::lower((string) $r->input('username')),'email'=>Str::lower((string) $r->input('email'))]);
        $data = $r->validate([...$this->profileRules(),
            'username'=>['required','regex:/^[a-z][a-z0-9_.]{2,24}$/','unique:users,username'],
            'email'=>'required|email|max:254|unique:users,email','name'=>'required|string|max:80',
            'password'=>['required','string','min:8','max:72','regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9]).+$/s'],
        ]);
        $data['preferences'] = array_replace(User::DEFAULT_PREFERENCES,$data['preferences'] ?? []);
        try {
            $user = User::create([...$data,'id'=>'ST-'.Str::ulid(),'role'=>'student','active'=>true]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['username'=>'That username or email is already registered.']);
        }
        Auth::login($user);
        $r->session()->regenerate();
        if ($user->preferences['newsletter']) { $this->confirmSubscription($user); }
        return response()->json(['message'=>'Account created.'],201);
    }

    public function login(Request $r): array
    {
        $data = $r->validate(['username'=>'required|string|max:64','password'=>'required|string|max:255']);
        if (!Auth::attempt(['username'=>Str::lower($data['username']),'password'=>$data['password'],'active'=>true])) {
            abort(401,'The username or password is incorrect.');
        }
        $r->session()->regenerate();
        return ['message'=>'Signed in.'];
    }

    public function logout(Request $r): array
    {
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();
        return ['message'=>'Signed out.'];
    }

    public function show(Request $r): array { return $r->user()->profile(); }

    public function update(Request $r): array
    {
        $user = $r->user();
        $subscribed = (bool) $user->preferences['newsletter'];
        if ($r->has('email')) { $r->merge(['email'=>Str::lower((string) $r->input('email'))]); }
        $data = $r->validate([...$this->profileRules(),
            'email'=>['sometimes','required','email','max:254',Rule::unique('users')->ignore($user->id)]]);
        if (isset($data['preferences'])) {
            $data['preferences'] = array_replace($user->preferences,$data['preferences']);
        }
        try { $user->update($data); }
        catch (UniqueConstraintViolationException) { throw ValidationException::withMessages(['email'=>'That email address is already registered.']); }
        if (!$subscribed && $user->preferences['newsletter']) { $this->confirmSubscription($user); }
        return ['message'=>'Profile updated.'];
    }

    public function delete(Request $r): array
    {
        $r->validate(['password'=>'required|string']);
        $user = $r->user();
        abort_unless(Hash::check($r->input('password'),$user->password),422,'Enter your current password to delete your profile.');
        DB::transaction(function () use ($user) {
            if ($user->role === 'admin') {
                $admins = User::where('role','admin')->where('active',true)->orderBy('id')->lockForUpdate()->pluck('id');
                abort_if($admins->count() < 2,422,'Assign another active administrator before deleting this account.');
            }
            // Preserve invoice and payroll foreign keys while removing the personal profile.
            $replacement = 'closed-'.Str::lower(Str::ulid());
            $user->update(['active'=>false,'name'=>'Closed account','email'=>$replacement.'@deleted.invalid',
                'username'=>$replacement,'password'=>Str::random(64),'picture'=>null,'card'=>null,'preferences'=>User::DEFAULT_PREFERENCES]);
            $user->delete();
        });
        $this->logout($r);
        return ['message'=>'Profile deleted. Financial records retained.'];
    }

    public function access(Request $r,string $id): array
    {
        abort_if($r->user()->id === $id,422,'Use another administrator to change your own access.');
        $data = $r->validate(['role'=>'required|in:admin,accounting,student,chef','active'=>'required|boolean']);
        User::findOrFail($id)->update($data);
        // Revoking sessions also prevents an old session from becoming active again after a temporary suspension.
        if (config('session.driver') === 'database') {
            DB::table(config('session.table','sessions'))->where('user_id',$id)->delete();
        }
        return ['message'=>'Access updated.'];
    }

    private function confirmSubscription(User $user): void
    {
        try {
            Mail::to($user->email)->send(new SubscriptionConfirmed($user->name));
        } catch (Throwable $error) {
            // A mail transport outage should not roll back a successful profile operation.
            report($error);
        }
    }

    private function profileRules(): array
    {
        return [
            'name'=>'sometimes|required|string|max:80',
            'picture'=>['sometimes','nullable','string','max:683000',function ($key,$value,$fail) {
                if ($value === 'assets/figma/imgFrame.svg') { return; }
                if (!preg_match('#^data:image/(png|jpeg|webp);base64,(.+)$#D',$value,$m)) {
                    $fail('Choose the institute avatar or a valid PNG, JPEG or WebP image.'); return;
                }
                $bytes = base64_decode($m[2],true);
                $info = $bytes === false ? false : @getimagesizefromstring($bytes);
                if (!$info || strlen($bytes)>512000 || $info['mime'] !== 'image/'.$m[1]) { $fail('Choose a valid picture up to 500 KB.'); }
            }],
            'card'=>'sometimes|nullable|array:last4,expiry,holder', 'card.last4'=>'required_with:card|in:4242',
            'card.expiry'=>['required_with:card','regex:#^(0[1-9]|1[0-2])/[0-9]{2}$#'],
            'card.holder'=>'required_with:card|string|max:80',
            'preferences'=>'sometimes|array:cuisine,vegetarian,newsletter,reducedMotion,audio',
            'preferences.cuisine'=>'sometimes|in:All,Egypt,Italy,Greece',
            'preferences.vegetarian'=>'sometimes|boolean','preferences.newsletter'=>'sometimes|boolean',
            'preferences.reducedMotion'=>'sometimes|boolean','preferences.audio'=>'sometimes|boolean',
            'cardNumber'=>'prohibited','cvc'=>'prohibited','role'=>'prohibited','active'=>'prohibited',
        ];
    }
}
