<?php
namespace app;

use app\controller\ApiController;
use app\exception\ApiException;
use app\support\ApiResponse;
use think\db\exception\DataNotFoundException;
use think\db\exception\ModelNotFoundException;
use think\exception\Handle;
use think\exception\HttpException;
use think\exception\HttpResponseException;
use think\exception\ValidateException;
use think\Request;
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
        if (!$this->isApiRequest($request)) {
            if ($this->app->isDebug()) {
                return parent::render($request, $e);
            }

            $status = $e instanceof HttpException ? $e->getStatusCode() : 500;

            return Response::create(self::friendlyErrorPage($status), 'html', $status);
        }

        $traceId = (string) $request->trace_id;

        if ($e instanceof HttpResponseException) {
            return $e->getResponse();
        }

        if ($e instanceof ApiException) {
            if ($e->errorCode === 'SESSION_EXPIRED') {
                ApiController::forgetAnswerSession($request, trim((string) $request->header('X-Share-Hash', '')));
            }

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

    private function isApiRequest(Request $request): bool
    {
        // 兼容部署在子路径（如 /wj/api/v1/...）时的路径前缀，避免 API 异常回退为 HTML 错误页。
        if (str_contains('/' . ltrim($request->pathinfo(), '/'), '/api/')) {
            return true;
        }

        $accept = strtolower((string) $request->header('Accept', ''));
        if (str_contains($accept, 'application/json')) {
            return true;
        }

        return strtolower((string) $request->header('X-Requested-With', '')) === 'xmlhttprequest';
    }

    private static function friendlyErrorPage(int $status): string
    {
        $title = $status === 404 ? '页面不存在' : '页面加载失败';

        return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $title . '</title>'
            . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
            . 'font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC",sans-serif;'
            . 'background:#f8fafc;color:#1f2937}.box{text-align:center;padding:32px}'
            . 'h1{font-size:20px;margin:0 0 12px}p{color:#667085;margin:0 0 20px;font-size:14px}'
            . 'button{border:0;border-radius:8px;padding:10px 20px;background:#2563eb;color:#fff;'
            . 'font-size:14px;cursor:pointer}</style></head><body><div class="box">'
            . '<h1>' . $title . '</h1><p>页面暂时无法正常加载，请重新加载或稍后重试。</p>'
            . '<button type="button" onclick="location.reload()">重新加载</button>'
            . '</div></body></html>';
    }
}
