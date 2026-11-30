<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\QuestionTypeRegistry;
use think\Response;

class QuestionType extends ApiController
{
    public function index(): Response
    {
        $items = [];
        foreach (QuestionTypeRegistry::all() as $type => $meta) {
            $items[] = [
                'type' => (string) $type,
                'name' => (string) ($meta['name'] ?? ''),
                'priority' => (string) ($meta['priority'] ?? ''),
                'answer' => (bool) ($meta['answer'] ?? false),
            ];
        }

        return $this->success($items);
    }
}
