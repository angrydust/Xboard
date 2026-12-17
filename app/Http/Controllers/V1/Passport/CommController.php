<?php

namespace App\Http\Controllers\V1\Passport;

use App\Http\Controllers\Controller;
use App\Http\Requests\Passport\CommSendEmailVerify;
use App\Jobs\SendEmailJob;
use App\Models\InviteCode;
use App\Models\User;
use App\Services\CaptchaService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

class CommController extends Controller
{

    public function sendEmailVerify(CommSendEmailVerify $request)
    {
        // 按 IP 限流，防止自动化脚本高频刷验证码接口
        $ip = $request->ip() ?: 'unknown';
        $minuteKey = "email_verify:ip:1m:{$ip}";
        $hourKey = "email_verify:ip:1h:{$ip}";
        if (RateLimiter::tooManyAttempts($minuteKey, 5) || RateLimiter::tooManyAttempts($hourKey, 20)) {
            return $this->fail([429, __('Sending frequently, please try again later')]);
        }

        // 验证人机验证码
        $captchaService = app(CaptchaService::class);
        [$captchaValid, $captchaError] = $captchaService->verify($request);
        if (!$captchaValid) {
            return $this->fail($captchaError);
        }

        $inputEmail = $request->input('email');
        $email = User::normalizeEmail($inputEmail);
        $isRegisteredEmail = User::byEmail($email)->exists();

        // 已开启停止新用户注册时，禁止向未注册邮箱发送验证码（不影响已注册用户找回密码）
        if ((int) admin_setting('stop_register', 0) && !$isRegisteredEmail) {
            return $this->fail([400, __('Registration has closed')]);
        }

        // 未开启邮箱验证且非已注册用户时，拒绝向陌生邮箱发送验证码
        if (!(int) admin_setting('email_verify', 0) && !$isRegisteredEmail) {
            return $this->fail([400, __('Email verification is not enabled')]);
        }

        // 检查白名单后缀限制
        if ((int) admin_setting('email_whitelist_enable', 0)) {
            if (!$isRegisteredEmail) {
                if (!Helper::emailSuffixVerify($inputEmail, Helper::getEmailSuffix())) {
                    return $this->fail([400, __('Email suffix is not in whitelist')]);
                }
            }
        }

        if (Cache::get(CacheKey::get('LAST_SEND_EMAIL_VERIFY_TIMESTAMP', $email))) {
            return $this->fail([400, __('Email verification code has been sent, please request again later')]);
        }

        RateLimiter::hit($minuteKey, 60);
        RateLimiter::hit($hourKey, 3600);

        $code = rand(100000, 999999);
        $subject = admin_setting('app_name', 'XBoard') . __('Email verification code');

        SendEmailJob::dispatch([
            'email' => $email,
            'subject' => $subject,
            'template_name' => 'verify',
            'template_value' => [
                'name' => admin_setting('app_name', 'XBoard'),
                'code' => $code,
                'url' => admin_setting('app_url')
            ]
        ]);

        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', $email), $code, 300);
        Cache::put(CacheKey::get('LAST_SEND_EMAIL_VERIFY_TIMESTAMP', $email), time(), 60);
        return $this->success(true);
    }

    public function pv(Request $request)
    {
        $inviteCode = InviteCode::where('code', $request->input('invite_code'))->first();
        if ($inviteCode) {
            $inviteCode->pv = $inviteCode->pv + 1;
            $inviteCode->save();
        }

        return $this->success(true);
    }

}
