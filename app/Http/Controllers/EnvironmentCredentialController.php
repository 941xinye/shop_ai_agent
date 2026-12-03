<?php

namespace App\Http\Controllers;

use App\Agent\EnvironmentSetup\EnvironmentCredentialVault;
use App\Agent\EnvironmentSetup\EnvironmentSetupAgent;
use App\Models\EnvironmentSetupRun;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class EnvironmentCredentialController extends Controller
{
    public function show(Request $request, EnvironmentSetupRun $run, EnvironmentCredentialVault $vault): View|Response
    {
        if (! $vault->formIsValid($run, (string) $request->query('token'))) {
            return response('一次性链接已使用或过期，请返回飞书重新发起。', 410);
        }

        return view('environment-setup-credentials', [
            'run' => $run,
            'action' => $request->fullUrl(),
        ]);
    }

    public function store(
        Request $request,
        EnvironmentSetupRun $run,
        EnvironmentCredentialVault $vault,
        EnvironmentSetupAgent $agent,
    ): Response {
        $rules = match ($run->platform) {
            'bt', 'cpanel' => [
                'host_public_key' => ['required', 'string', 'max:4096', 'regex:/^(?:ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp256) [A-Za-z0-9+\\/=]+(?: [A-Za-z0-9_.@:-]+)?$/'],
                'private_key' => ['required', 'string', 'min:40', 'max:20000'],
            ],
            'windows' => ['password' => ['required', 'string', 'max:4096']],
            default => ['platform' => ['required']],
        };

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            // 直接返回 422，不走 redirect(withInput)，防止私钥进入 Session。
            return response('凭证格式校验失败，输入未保存。请检查后重新提交。', 422);
        }

        $validated = $validator->validated();
        unset($validated['platform']);

        if (! $vault->acceptForm($run, (string) $request->query('token'), $validated)) {
            return response('一次性链接已使用或过期，请返回飞书重新发起。', 410);
        }

        if (! $agent->credentialsSubmitted($run->fresh())) {
            return response('凭证已接收，但确认卡发送或执行计划生成失败；凭证已清除，请返回飞书重新发起。', 502);
        }

        return response('凭证已安全接收，请返回飞书检查并确认执行计划。');
    }
}
