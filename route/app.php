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
    $html = is_file($file) ? file_get_contents($file) : '';

    if ($html === false || $html === '') {
        return Response::create('<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>页面未就绪</title></head><body><p>页面资源尚未就绪，请稍后重试。</p></body></html>', 'html', 200);
    }

    return Response::create($html, 'html', 200);
};

Route::get('admin', static function () use ($renderStaticPage) {
    return $renderStaticPage('admin/index.html');
});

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
Route::post('api/v1/auth/register', 'api.v1.Auth/register');
Route::post('api/v1/auth/login', 'api.v1.Auth/login');

// 签名下载链接无需 Bearer 头，凭证本身携带团队与文件归属。
Route::get('api/v1/attachments/:id/download', 'api.v1.Upload/download');

Route::group('api/v1', function () {
    Route::get('auth/me', 'api.v1.Auth/me');
    Route::get('dashboard/overview', 'api.v1.Dashboard/overview');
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
    Route::get('surveys/:id/versions', 'api.v1.Survey/versions');
    Route::get('surveys/:id/channels', 'api.v1.Survey/channels');
    Route::post('surveys/:id/channels', 'api.v1.Survey/createChannel');
    Route::put('surveys/:id/draft', 'api.v1.Survey/saveDraft');
    Route::post('surveys/:id/publish', 'api.v1.Survey/publish');
    Route::post('surveys/:id/approval', 'api.v1.Survey/requestApproval');
    Route::post('surveys/:id/pause', 'api.v1.Survey/pause');
    Route::post('surveys/:id/resume', 'api.v1.Survey/resume');
    Route::post('surveys/:id/close', 'api.v1.Survey/close');
    Route::post('surveys/:id/duplicate', 'api.v1.Survey/duplicate');
    Route::post('surveys/:id/withdraw-approval', 'api.v1.Survey/withdrawApproval');
    Route::get('exams/:id/review-items', 'api.v1.Exam/reviewItems');
    Route::get('exams/:id/attempts', 'api.v1.Exam/attempts');
    Route::post('exam-attempts/:id/grade', 'api.v1.ExamAttempt/grade');
    Route::get('exam-attempts/:id/report', 'api.v1.ExamAttempt/report');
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
