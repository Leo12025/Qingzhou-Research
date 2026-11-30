<?php
namespace app;

use app\exception\ApiException;
use app\support\ApiResponse;
use think\db\exception\DataNotFoundException;
use think\db\exception\ModelNotFoundException;
use think\exception\Handle;
use think\exception\HttpException;
use think\exception\HttpResponseException;
use think\exception\ValidateException;
use think\Response;
use Throwable;

/**
 * 应用异常处理类
 */
class ExceptionHandle extends Handle
{
    /**
     * 不需要记录信息（日志）的异常类列表
     * @var array
     */
    protected $ignoreReport = [
        HttpException::class,
        HttpResponseException::class,
        ModelNotFoundException::class,
        DataNotFoundException::class,
        ValidateException::class,
    ];

    /**
     * 记录异常信息（包括日志或者其它方式记录）
     *
     * @access public
     * @param Throwable $exception
     * @return void
     */
    public function report(Throwable $exception): void
    {
        if ($exception instanceof ApiException) {
            return;
        }

        parent::report($exception);
    }

    /**
     * Render an exception into an HTTP response.
     *
     * @access public
     * @param \think\Request   $request
     * @param Throwable $e
     * @return Response
     */
    public function render($request, Throwable $e): Response
    {
        if (!str_starts_with($request->pathinfo(), 'api/')) {
            return parent::render($request, $e);
        }

        $traceId = (string) $request->trace_id;

        if ($e instanceof HttpResponseException) {
            return $e->getResponse();
        }

        if ($e instanceof ApiException) {
            return ApiResponse::error(
                $e->errorCode,
                $e->getMessage(),
                $e->httpStatus,
                $e->errors,
                $traceId
            );
        }

        if ($e instanceof ValidateException) {
            $error = $e->getError();
            $errors = is_array($error) ? $error : [];
            $message = is_string($error) && $error !== '' ? $error : '参数校验失败';

            return ApiResponse::error('VALIDATION_FAILED', $message, 422, $errors, $traceId);
        }

        if ($e instanceof ModelNotFoundException || $e instanceof DataNotFoundException) {
            return ApiResponse::error('SHARE_HASH_NOT_FOUND', '资源不存在', 404, [], $traceId);
        }

        if ($e instanceof HttpException) {
            $status = $e->getStatusCode();
            $code = match ($status) {
                401 => 'AUTH_REQUIRED',
                403 => 'AUTH_FORBIDDEN',
                404 => 'SHARE_HASH_NOT_FOUND',
                429 => 'RATE_LIMITED',
                default => 'INTERNAL_ERROR',
            };
            $message = $e->getMessage() !== '' ? $e->getMessage() : '请求失败';

            return ApiResponse::error($code, $message, $status, [], $traceId);
        }

        return ApiResponse::error('INTERNAL_ERROR', '服务器内部错误', 500, [], $traceId);
    }
}
