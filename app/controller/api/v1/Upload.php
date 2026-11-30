<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\exception\ApiException;
use app\service\AttachmentService;
use think\file\UploadedFile;
use think\Response;

class Upload extends ApiController
{
    public function sign(): Response
    {
        return $this->success(AttachmentService::sign($this->request->param(), $this->teamId()));
    }

    public function callback(): Response
    {
        $file = $this->request->file('file');
        if (!$file instanceof UploadedFile) {
            throw ApiException::validation('缺少上传文件', ['file' => ['请上传文件']]);
        }

        return $this->success(AttachmentService::callback($this->request->param(), $file, $this->teamId()));
    }

    public function signedUrl(int $id): Response
    {
        return $this->success(AttachmentService::signedUrl($id, $this->teamId()));
    }

    public function download(int $id): Response
    {
        $token = trim((string) $this->request->param('token', ''));
        $expire = (int) $this->request->param('expire', 0);
        $file = AttachmentService::download($id, $token, $expire);

        $content = file_get_contents($file['path']);
        if ($content === false) {
            throw ApiException::of('ATTACHMENT_NOT_FOUND', '附件文件不存在', 404);
        }

        $fileName = rawurlencode($file['original_name']);
        $response = Response::create($content, 'html', 200);

        return $response->header([
            'Content-Type' => $file['mime_type'],
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"; filename*=UTF-8''{$fileName}",
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function delete(int $id): Response
    {
        return $this->success(AttachmentService::delete($id, $this->teamId()));
    }
}
