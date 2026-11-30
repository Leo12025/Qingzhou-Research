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

Route::get('think', function () {
    return 'hello,ThinkPHP8!';
});

Route::get('hello/:name', 'index/hello');

Route::get('api/v1/ping', 'api.v1.Ping/index');

Route::group('api/v1', function () {
    Route::get('auth/me', 'api.v1.Auth/me');

    Route::get('surveys', 'api.v1.Survey/index');
    Route::post('surveys', 'api.v1.Survey/create');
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
    Route::get('surveys/:id', 'api.v1.Survey/read');
})->middleware([
    \app\middleware\Authenticate::class,
    \app\middleware\Idempotency::class,
]);

Route::group('api/s', function () {
    Route::get('links/:hash', 'api.s.Link/show');
    Route::post('links/:hash/sessions', 'api.s.Link/createSession');
    Route::get('sessions/:token/questions', 'api.s.Session/questions');
    Route::put('sessions/:token/answers', 'api.s.Session/saveAnswers');
    Route::post('sessions/:token/submit', 'api.s.Session/submit');
    Route::get('sessions/:token/result', 'api.s.Session/result');
})->middleware([
    \app\middleware\Idempotency::class,
]);
