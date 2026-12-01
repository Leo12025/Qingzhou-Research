<?php

declare(strict_types=1);

namespace app\controller\api\v1;

use app\controller\ApiController;
use app\service\AdvancedService;
use app\service\QuestionTypeRegistry;
use think\Response;

class QuestionType extends ApiController
{
    public function index(): Response
    {
        $advanced = AdvancedService::isEnabled($this->teamId());
        $items = [];
        foreach (QuestionTypeRegistry::all() as $type => $meta) {
            if (!$advanced && QuestionTypeRegistry::isExamType((string) $type)) {
                continue;
            }
            $items[] = [
                'type' => (string) $type,
                'name' => (string) ($meta['name'] ?? ''),
                'priority' => (string) ($meta['priority'] ?? ''),
                'answer' => (bool) ($meta['answer'] ?? false),
                'requires_advanced' => QuestionTypeRegistry::isExamType((string) $type),
            ];
        }

        return $this->success($items);
    }
}
