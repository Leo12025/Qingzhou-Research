<?php

declare(strict_types=1);

namespace app\exception;

use RuntimeException;
use Throwable;

class ApiException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 400,
        public readonly array $errors = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function of(string $code, string $message, int $status = 400, array $errors = []): self
    {
        return new self($code, $message, $status, $errors);
    }

    public static function authRequired(): self
    {
        return self::of('AUTH_REQUIRED', '请先登录', 401);
    }

    public static function tokenExpired(): self
    {
        return self::of('TOKEN_EXPIRED', '登录已过期，请重新登录', 401);
    }

    public static function authForbidden(): self
    {
        return self::of('AUTH_FORBIDDEN', '无权访问该资源', 403);
    }

    public static function validation(
        string $message = '参数校验失败',
        array $errors = [],
        ?Throwable $previous = null
    ): self {
        return new self('VALIDATION_FAILED', $message, 422, $errors, $previous);
    }

    public static function idempotencyConflict(): self
    {
        return self::of('IDEMPOTENCY_CONFLICT', 'Idempotency-Key 已被其他请求使用', 409);
    }

    public static function surveyStateConflict(string $message = '问卷当前状态不允许该操作'): self
    {
        return self::of('SURVEY_STATE_CONFLICT', $message, 409);
    }

    public static function approvalRequired(): self
    {
        return self::of('APPROVAL_REQUIRED', '问卷需要发布审批', 403);
    }

    public static function shareHashNotFound(): self
    {
        return self::of('SHARE_HASH_NOT_FOUND', '短链不存在或已失效', 404);
    }

    public static function rateLimited(?string $message = null): self
    {
        return self::of('RATE_LIMITED', $message ?? '请求过于频繁，请稍后再试', 429);
    }

    public static function internalError(): self
    {
        return self::of('INTERNAL_ERROR', '服务器内部错误', 500);
    }
}
