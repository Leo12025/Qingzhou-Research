<?php
// +----------------------------------------------------------------------
// | ThinkPHP [ WE CAN DO IT JUST THINK ]
// +----------------------------------------------------------------------
// | Copyright (c) 2006~2018 http://thinkphp.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
// | Author: liu21st <liu21st@gmail.com>
// +----------------------------------------------------------------------
use think\facade\Route;
use think\Response;

$renderStaticPage = static function (string $relativePath): Response {
    $file = public_path() . 'static' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
    $html = is_file($file) && is_readable($file) ? @file_get_contents($file) : '';

    if ($html === false || $html === '') {
        return Response::create('<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>页面未就绪</title></head><body><p>页面资源尚未就绪，请稍后重试。</p></body></html>', 'html', 200);
    }

    $directory = dirname($relativePath);
    $assetDir = public_path() . 'static' . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $directory) . DIRECTORY_SEPARATOR;
    $versionParts = [];
    foreach (['app.js', 'styles.css'] as $asset) {
        $assetFile = $assetDir . $asset;
        $versionParts[] = is_file($assetFile) && is_readable($assetFile)
            ? (string) @hash_file('crc32b', $assetFile)
            : 'none';
    }
    $html = str_replace('__ASSET_VERSION__', implode('-', $versionParts), $html);

    return Response::create($html, 'html', 200)->header([
        'Cache-Control' => 'no-store, no-cache, must-revalidate',
    ]);
};

Route::get('install', 'Install/index');
Route::post('install/check', 'Install/check');
Route::post('install/run', 'Install/run');

Route::get('upgrade', 'Upgrade/index');
Route::post('upgrade/check', 'Upgrade/check');
Route::post('upgrade/run', 'Upgrade/run');

Route::get('', static function () use ($renderStaticPage) {
    return $renderStaticPage('home/index.html');
});

Route::get('home', static function () use ($renderStaticPage) {
    return $renderStaticPage('home/index.html');
});

Route::get('admin', static function () use ($renderStaticPage) {
    return $renderStaticPage('admin/index.html');
});

// 管理端为 hash 路由 SPA：刷新或代理补出子路径时统一回退到管理端入口页。
Route::get('admin/:any', static function () use ($renderStaticPage) {
    return $renderStaticPage('admin/index.html');
})->pattern(['any' => '.*']);

Route::get('s/:hash', static function (string $hash) use ($renderStaticPage) {
    if (!preg_match('/^[A-Za-z0-9_-]{6,64}$/', $hash)) {
        return Response::create('<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>无效短链</title></head><body><p>短链格式不正确。</p></body></html>', 'html', 404);
    }

    return $renderStaticPage('answer/index.html');
});

Route::get('think', function () {
    return 'hello,ThinkPHP8!';
});

Route::get('hello/:name', 'index/hello');

Route::get('api/v1/ping', 'api.v1.Ping/index');
Route::get('api/v1/auth/registration-config', 'api.v1.Auth/registrationConfig');
Route::post('api/v1/auth/register', 'api.v1.Auth/register');
Route::post('api/v1/auth/login', 'api.v1.Auth/login');

// 签名下载链接无需 Bearer 头，凭证本身携带团队与文件归属。
Route::get('api/v1/attachments/:id/download', 'api.v1.Upload/download');

// 企微 OAuth 回调由企微服务器/浏览器直接访问，团队 ID 固化在路径中，不走 Bearer 鉴权。
Route::get('api/v1/wecom/callback/:teamId', 'api.v1.Wecom/callback');

Route::group('api/open/v1', function () {
    Route::get('surveys/:id/stats', 'api.v1.OpenData/stats');
    Route::get('surveys/:id/responses', 'api.v1.OpenData/responses');
    Route::get('surveys', 'api.v1.OpenData/surveys');
});

Route::group('api/v1', function () {
    Route::get('auth/me', 'api.v1.Auth/me');
    Route::post('auth/logout', 'api.v1.Auth/logout');
    Route::put('tenant/settings', 'api.v1.Tenant/saveSettings');
    Route::get('tenant/users', 'api.v1.Tenant/users');
    Route::post('tenant/users', 'api.v1.Tenant/saveUser');
    Route::put('tenant/users/:id', 'api.v1.Tenant/saveUser');
    Route::get('tenant/teams', 'api.v1.Tenant/teams');
    Route::post('tenant/teams/merge', 'api.v1.Tenant/mergeTeams');
    Route::post('tenant/teams/split', 'api.v1.Tenant/splitTeam');
    Route::post('tenant/teams', 'api.v1.Tenant/createTeam');
    Route::put('tenant/teams/:id', 'api.v1.Tenant/updateTeam');
    Route::post('tenant/members', 'api.v1.Tenant/addMember');
    Route::put('tenant/members/:id', 'api.v1.Tenant/updateMember');
    Route::delete('tenant/members/:id', 'api.v1.Tenant/deleteMember');
    Route::get('tenant', 'api.v1.Tenant/index');
    Route::get('team-center/settings', 'api.v1.TeamCenter/settings')->middleware(\app\middleware\AdvancedFeature::class);
    Route::put('team-center/settings', 'api.v1.TeamCenter/saveSettings')->middleware(\app\middleware\AdvancedFeature::class);
    Route::get('team-center/users', 'api.v1.TeamCenter/users');
    Route::put('team-center/users/:id', 'api.v1.TeamCenter/saveUser');
    Route::delete('team-center/members/:id', 'api.v1.TeamCenter/deleteMember');
    Route::get('team-center/registration-tokens', 'api.v1.TeamCenter/registrationTokens');
    Route::post('team-center/registration-tokens', 'api.v1.TeamCenter/createRegistrationToken');
    Route::put('team-center/registration-tokens/:id', 'api.v1.TeamCenter/disableRegistrationToken');
    Route::get('team-center', 'api.v1.TeamCenter/index');
    Route::put('team-center', 'api.v1.TeamCenter/updateTeam');
    Route::get('dashboard/overview', 'api.v1.Dashboard/overview');
    Route::get('dashboard/board', 'api.v1.Dashboard/board');
    Route::get('open-platform/tokens', 'api.v1.OpenPlatform/tokens');
    Route::post('open-platform/tokens', 'api.v1.OpenPlatform/createToken');
    Route::delete('open-platform/tokens/:id', 'api.v1.OpenPlatform/revokeToken');
    Route::get('open-platform/endpoints', 'api.v1.OpenPlatform/endpoints');
    Route::post('open-platform/endpoints', 'api.v1.OpenPlatform/saveEndpoint');
    Route::put('open-platform/endpoints/:id', 'api.v1.OpenPlatform/saveEndpoint');
    Route::delete('open-platform/endpoints/:id', 'api.v1.OpenPlatform/deleteEndpoint');
    Route::get('open-platform/deliveries', 'api.v1.OpenPlatform/deliveries');
    Route::group('wecom', function () {
        Route::get('config', 'api.v1.Wecom/config');
        Route::put('config', 'api.v1.Wecom/saveConfig');
        Route::get('departments', 'api.v1.Wecom/departments');
        Route::post('departments/import', 'api.v1.Wecom/importDirectory');
        Route::get('members', 'api.v1.Wecom/members');
        Route::post('members', 'api.v1.Wecom/bindMember');
        Route::delete('members/:id', 'api.v1.Wecom/unbindMember');
        Route::post('messages/:id/send', 'api.v1.Wecom/send');
        Route::get('messages', 'api.v1.Wecom/messages');
        Route::post('messages', 'api.v1.Wecom/queueMessage');
    })->middleware([
        \app\middleware\AdvancedFeature::class,
        \app\middleware\WecomFeature::class,
    ]);
    Route::get('trust/surveys/:id/chain', 'api.v1.Insight/chain')->middleware(\app\middleware\AdvancedFeature::class);
    Route::post('trust/surveys/:id/anchor', 'api.v1.Insight/anchor')->middleware(\app\middleware\AdvancedFeature::class);
    Route::get('ai/templates', 'api.v1.Insight/templates')->middleware(\app\middleware\AdvancedFeature::class);
    Route::post('ai/tasks/:id/run', 'api.v1.Insight/runTask')->middleware(\app\middleware\AdvancedFeature::class);
    Route::get('ai/tasks', 'api.v1.Insight/tasks')->middleware(\app\middleware\AdvancedFeature::class);
    Route::post('ai/tasks', 'api.v1.Insight/createTask')->middleware(\app\middleware\AdvancedFeature::class);
    Route::get('ai/reports', 'api.v1.Insight/reports')->middleware(\app\middleware\AdvancedFeature::class);
    Route::get('insights/overview', 'api.v1.Insight/insights')->middleware(\app\middleware\AdvancedFeature::class);
    Route::post('insights/events', 'api.v1.Insight/recordEvent')->middleware(\app\middleware\AdvancedFeature::class);
    Route::get('question-types', 'api.v1.QuestionType/index');

    Route::post('uploads/sign', 'api.v1.Upload/sign');
    Route::post('uploads/callback', 'api.v1.Upload/callback');

    Route::get('attachments/:id/signed-url', 'api.v1.Upload/signedUrl');
    Route::delete('attachments/:id', 'api.v1.Upload/delete');

    Route::post('templates/:id/create-survey', 'api.v1.Template/createSurvey');
    Route::delete('templates/:id', 'api.v1.Template/delete');
    Route::get('templates', 'api.v1.Template/index');

    Route::get('surveys/:id/logic/validate', 'api.v1.LogicValidation/check');
    Route::post('surveys/:id/logic/validate', 'api.v1.LogicValidation/check');
    Route::post('surveys/:id/logic/preview', 'api.v1.LogicValidation/preview');
    Route::post('surveys/:id/answers/validate', 'api.v1.LogicValidation/answers');
    Route::post('surveys/:id/save-as-template', 'api.v1.Template/saveAsTemplate');

    Route::get('approvals', 'api.v1.Approval/index');
    Route::post('approvals/:id/approve', 'api.v1.Approval/approve');
    Route::post('approvals/:id/reject', 'api.v1.Approval/reject');

    Route::get('surveys/:id/stats', 'api.v1.Survey/stats');
    Route::get('surveys/:id/responses', 'api.v1.Survey/responses');
    Route::post('surveys/:id/query/import', 'api.v1.Query/import');
    Route::get('surveys/:id/query/config', 'api.v1.Query/config');
    Route::put('surveys/:id/query/config', 'api.v1.Query/saveConfig');
    Route::post('surveys/:id/exports', 'api.v1.Export/create');
    Route::get('exports/:jobId', 'api.v1.Export/status');
    Route::get('surveys/:id/versions', 'api.v1.Survey/versions');
    Route::get('surveys/:id/channels', 'api.v1.Survey/channels');
    Route::post('surveys/:id/channels', 'api.v1.Survey/createChannel');
    Route::put('surveys/:id/draft', 'api.v1.Survey/saveDraft');
    Route::get('surveys/:id/publish-preview', 'api.v1.Survey/publishPreview');
    Route::post('surveys/:id/publish', 'api.v1.Survey/publish');
    Route::post('surveys/:id/approval', 'api.v1.Survey/requestApproval');
    Route::post('surveys/:id/pause', 'api.v1.Survey/pause');
    Route::post('surveys/:id/resume', 'api.v1.Survey/resume');
    Route::post('surveys/:id/close', 'api.v1.Survey/close');
    Route::post('surveys/:id/duplicate', 'api.v1.Survey/duplicate');
    Route::post('surveys/:id/withdraw-approval', 'api.v1.Survey/withdrawApproval');
    Route::get('exams/:id/review-items', 'api.v1.Exam/reviewItems')->middleware(\app\middleware\AdvancedFeature::class);
    Route::get('exams/:id/attempts', 'api.v1.Exam/attempts')->middleware(\app\middleware\AdvancedFeature::class);
    Route::post('exam-attempts/:id/grade', 'api.v1.ExamAttempt/grade')->middleware(\app\middleware\AdvancedFeature::class);
    Route::get('exam-attempts/:id/report', 'api.v1.ExamAttempt/report')->middleware(\app\middleware\AdvancedFeature::class);
    Route::delete('surveys/:id', 'api.v1.Survey/delete');
    Route::get('surveys/:id', 'api.v1.Survey/read');
    Route::get('surveys', 'api.v1.Survey/index');
    Route::post('surveys', 'api.v1.Survey/create');
})->middleware([
    \app\middleware\Authenticate::class,
    \app\middleware\Idempotency::class,
]);

Route::group('api/s', function () {
    Route::get('links/:hash', 'api.s.Link/show');
    Route::post('links/:hash/sessions', 'api.s.Link/createSession');
    Route::post('links/:hash/query', 'api.s.Query/search');

    Route::get('session/questions', 'api.s.Session/questions');
    Route::get('session/answers', 'api.s.Session/answers');
    Route::put('session/answers', 'api.s.Session/saveAnswers');
    Route::post('session/submit', 'api.s.Session/submit');
    Route::get('session/result', 'api.s.Session/result');
    Route::post('session/events', 'api.s.ExamEvent/record');
    Route::post('session/uploads/sign', 'api.s.Session/uploadSign');
    Route::post('session/uploads/callback', 'api.s.Session/uploadCallback');
    Route::get('session/attachments/:id/signed-url', 'api.s.Session/attachmentSignedUrl');

    Route::post('sessions/:token/uploads/sign', 'api.s.Session/uploadSign');
    Route::post('sessions/:token/uploads/callback', 'api.s.Session/uploadCallback');
    Route::get('sessions/:token/attachments/:id/signed-url', 'api.s.Session/attachmentSignedUrl');
    Route::get('sessions/:token/questions', 'api.s.Session/questions');
    Route::get('sessions/:token/answers', 'api.s.Session/answers');
    Route::put('sessions/:token/answers', 'api.s.Session/saveAnswers');
    Route::post('sessions/:token/submit', 'api.s.Session/submit');
    Route::get('sessions/:token/result', 'api.s.Session/result');
    Route::post('sessions/:token/events', 'api.s.ExamEvent/record');
})->middleware([
    \app\middleware\Idempotency::class,
]);
