<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\ExportService;
use think\Response;

class Export extends ApiController
{
    public function create(int $id): Response
    {
        $result = ExportService::create(
            $id,
            $this->userId(),
            $this->teamId(),
            $this->request->param(),
            (string) $this->request->ip()
        );
        $jobId = (int) $result['job_id'];

        // 先返回 pending，再在响应结束后执行生成，避免创建接口被导出阻塞。
        register_shutdown_function(static function () use ($jobId): void {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            ExportService::generate($jobId);
        });

        return $this->success($result);
    }

    public function status(int $jobId): Response
    {
        return $this->success(ExportService::status($jobId, $this->userId(), $this->teamId()));
    }
}
