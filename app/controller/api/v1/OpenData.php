<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\OpenApiService;
use think\Response;

final class OpenData extends ApiController
{
    public function surveys(): Response
    {
        $credential = OpenApiService::authenticate($this->request, 'surveys:read');

        return $this->success(OpenApiService::surveys((int) $credential['team_id'], $this->request->param()));
    }

    public function stats(int $id): Response
    {
        $credential = OpenApiService::authenticate($this->request, 'stats:read');

        return $this->success(OpenApiService::stats((int) $credential['team_id'], $id));
    }

    public function responses(int $id): Response
    {
        $credential = OpenApiService::authenticate($this->request, 'responses:read');

        return $this->success(OpenApiService::responses(
            (int) $credential['team_id'],
            $id,
            $this->request->param()
        ));
    }
}
