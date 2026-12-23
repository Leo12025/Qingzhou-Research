<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;

final class TemplateService
{
    public static function index(int $userId, array $query): array
    {
        $category = trim((string) ($query['category'] ?? ''));
        $keyword = trim((string) ($query['keyword'] ?? ''));

        $db = Db::table('templates')->where(function ($query) use ($userId): void {
            $query->where('is_public', 1)->whereOr('created_by', $userId);
        });
        if ($category !== '') {
            $db->where('category', $category);
        }
        if ($keyword !== '') {
            $db->where(function ($query) use ($keyword): void {
                $query->whereLike('name', '%' . $keyword . '%')
                    ->whereOr('category', 'like', '%' . $keyword . '%');
            });
        }

        $rows = $db->order('id', 'desc')->select()->toArray();
        $items = array_map(static function (array $row): array {
            return self::format(
                (int) $row['id'],
                (string) $row['name'],
                $row['category'] === null ? null : (string) $row['category'],
                (string) $row['type'],
                (bool) $row['is_public'],
                self::decode($row['content_json'] ?? null),
                (string) $row['created_at']
            );
        }, $rows);

        $builtins = array_values(array_filter(
            self::builtins(),
            static function (array $item) use ($category, $keyword): bool {
                if ($category !== '' && $item['category'] !== $category) {
                    return false;
                }
                if ($keyword !== '' && !str_contains($item['name'] . ' ' . $item['category'], $keyword)) {
                    return false;
                }

                return true;
            }
        ));

        return array_merge($builtins, $items);
    }

    public static function find(string $id, int $userId): array
    {
        $builtins = self::builtins();
        if (isset($builtins[$id])) {
            return $builtins[$id];
        }

        $numericId = ctype_digit($id) ? (int) $id : 0;
        if ($numericId <= 0) {
            throw ApiException::authForbidden();
        }
        $row = Db::table('templates')
            ->where('id', $numericId)
            ->where(function ($query) use ($userId): void {
                $query->where('is_public', 1)->whereOr('created_by', $userId);
            })
            ->find();
        if ($row === null) {
            throw ApiException::authForbidden();
        }

        return self::format(
            (int) $row['id'],
            (string) $row['name'],
            $row['category'] === null ? null : (string) $row['category'],
            (string) $row['type'],
            (bool) $row['is_public'],
            self::decode($row['content_json'] ?? null),
            (string) $row['created_at']
        );
    }

    public static function createSurvey(string $id, int $userId, int $teamId): array
    {
        $template = self::find($id, $userId);

        return SurveyService::create($template['draft'], $userId, $teamId);
    }

    public static function saveAsTemplate(int $surveyId, int $userId, int $teamId, array $payload): array
    {
        $survey = SurveyService::detail($surveyId, $userId, $teamId);
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw ApiException::validation('模板名称不能为空', ['name' => ['请填写模板名称']]);
        }
        if (mb_strlen($name) > 128) {
            throw ApiException::validation('模板名称过长', ['name' => ['最多 128 个字符']]);
        }

        $category = trim((string) ($payload['category'] ?? ''));
        if (mb_strlen($category) > 64) {
            throw ApiException::validation('模板分类过长', ['category' => ['最多 64 个字符']]);
        }

        $draft = is_array($survey['draft'] ?? null) ? $survey['draft'] : [];
        SurveyService::assertDraftAllowed($draft, $teamId);
        if (isset($draft['settings']) && is_array($draft['settings'])) {
            unset($draft['settings']['access_password']);
        }

        $now = date('Y-m-d H:i:s');
        $id = Db::table('templates')->insertGetId([
            'name' => $name,
            'category' => $category === '' ? null : $category,
            'type' => (string) ($draft['type'] ?? $survey['type'] ?? 'survey'),
            'content_json' => json_encode(
                $draft,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ),
            'is_public' => 0,
            'created_by' => $userId,
            'created_at' => $now,
        ]);

        return self::format(
            (int) $id,
            $name,
            $category === '' ? null : $category,
            (string) ($draft['type'] ?? $survey['type'] ?? 'survey'),
            false,
            $draft,
            $now
        );
    }

    public static function delete(string $id, int $userId): array
    {
        $builtins = self::builtins();
        if (isset($builtins[$id])) {
            throw ApiException::authForbidden();
        }
        $numericId = ctype_digit($id) ? (int) $id : 0;
        if ($numericId <= 0) {
            throw ApiException::authForbidden();
        }

        $deleted = Db::table('templates')
            ->where('id', $numericId)
            ->where('created_by', $userId)
            ->where('is_public', 0)
            ->delete();
        if ($deleted === 0) {
            throw ApiException::authForbidden();
        }

        return ['deleted' => true];
    }

    private static function format(
        int|string $id,
        string $name,
        ?string $category,
        string $type,
        bool $isPublic,
        array $draft,
        string $createdAt
    ): array {
        return [
            'id' => $id,
            'name' => $name,
            'category' => $category,
            'type' => $type,
            'is_public' => $isPublic,
            'draft' => $draft,
            'created_at' => $createdAt,
        ];
    }

    private static function decode(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $data = json_decode($json, true);

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<string, array>
     */
    private static function builtins(): array
    {
        return [
            'builtin_satisfaction' => [
                'id' => 'builtin_satisfaction',
                'name' => '客户满意度调查',
                'category' => 'satisfaction',
                'type' => 'survey',
                'is_public' => true,
                'draft' => [
                    'title' => '客户满意度调查',
                    'description' => '<p>我们想了解您对本次服务的真实感受，预计用时 2 分钟。</p>',
                    'type' => 'survey',
                    'groups' => [
                        [
                            'id' => 'g1',
                            'title' => '整体体验',
                            'sort_order' => 0,
                            'questions' => [
                                [
                                    'id' => 'q1',
                                    'code' => 'Q1',
                                    'type' => 'single_choice',
                                    'title' => '您对本次服务的整体满意度如何？',
                                    'required' => true,
                                    'sort_order' => 0,
                                    'options' => [
                                        ['id' => 'o1_1', 'code' => 'A', 'label' => '非常满意'],
                                        ['id' => 'o1_2', 'code' => 'B', 'label' => '满意'],
                                        ['id' => 'o1_3', 'code' => 'C', 'label' => '一般'],
                                        ['id' => 'o1_4', 'code' => 'D', 'label' => '不满意'],
                                        ['id' => 'o1_5', 'code' => 'E', 'label' => '非常不满意'],
                                    ],
                                ],
                                [
                                    'id' => 'q2',
                                    'code' => 'Q2',
                                    'type' => 'rating',
                                    'title' => '请为服务响应速度打分',
                                    'description' => '1 分表示很慢，5 分表示很快',
                                    'required' => true,
                                    'sort_order' => 1,
                                    'options' => [],
                                ],
                                [
                                    'id' => 'q3',
                                    'code' => 'Q3',
                                    'type' => 'multiple_choice',
                                    'title' => '您最看重哪些方面？（可多选）',
                                    'required' => false,
                                    'sort_order' => 2,
                                    'options' => [
                                        ['id' => 'o3_1', 'code' => 'A', 'label' => '响应速度'],
                                        ['id' => 'o3_2', 'code' => 'B', 'label' => '服务态度'],
                                        ['id' => 'o3_3', 'code' => 'C', 'label' => '专业程度'],
                                        ['id' => 'o3_4', 'code' => 'D', 'label' => '后续跟进'],
                                    ],
                                ],
                                [
                                    'id' => 'q4',
                                    'code' => 'Q4',
                                    'type' => 'textarea',
                                    'title' => '还有什么建议可以帮助我们改进？',
                                    'required' => false,
                                    'sort_order' => 3,
                                    'options' => [],
                                ],
                            ],
                        ],
                    ],
                    'logic' => [],
                    'settings' => [
                        'access_type' => 'public',
                        'show_progress' => true,
                        'allow_save_draft' => true,
                        'success_text' => '<p>感谢您的反馈！</p>',
                    ],
                ],
                'created_at' => '2026-01-01 00:00:00',
            ],
            'builtin_nps' => [
                'id' => 'builtin_nps',
                'name' => 'NPS 净推荐值调查',
                'category' => 'nps',
                'type' => 'survey',
                'is_public' => true,
                'draft' => [
                    'title' => 'NPS 净推荐值调查',
                    'description' => '<p>只需 3 个问题，帮助我们了解您的推荐意愿。</p>',
                    'type' => 'survey',
                    'groups' => [
                        [
                            'id' => 'g1',
                            'title' => '推荐意愿',
                            'sort_order' => 0,
                            'questions' => [
                                [
                                    'id' => 'q1',
                                    'code' => 'Q1',
                                    'type' => 'single_choice',
                                    'title' => '您有多大可能向朋友推荐我们？',
                                    'required' => true,
                                    'sort_order' => 0,
                                    'options' => [
                                        ['id' => 'o1_0', 'code' => 'N0', 'label' => '0 - 完全不可能'],
                                        ['id' => 'o1_1', 'code' => 'N1', 'label' => '1'],
                                        ['id' => 'o1_2', 'code' => 'N2', 'label' => '2'],
                                        ['id' => 'o1_3', 'code' => 'N3', 'label' => '3'],
                                        ['id' => 'o1_4', 'code' => 'N4', 'label' => '4'],
                                        ['id' => 'o1_5', 'code' => 'N5', 'label' => '5'],
                                        ['id' => 'o1_6', 'code' => 'N6', 'label' => '6'],
                                        ['id' => 'o1_7', 'code' => 'N7', 'label' => '7'],
                                        ['id' => 'o1_8', 'code' => 'N8', 'label' => '8'],
                                        ['id' => 'o1_9', 'code' => 'N9', 'label' => '9'],
                                        ['id' => 'o1_10', 'code' => 'N10', 'label' => '10 - 极有可能'],
                                    ],
                                ],
                                [
                                    'id' => 'q2',
                                    'code' => 'Q2',
                                    'type' => 'single_choice',
                                    'title' => '影响您评分的主要原因是什么？',
                                    'required' => false,
                                    'sort_order' => 1,
                                    'options' => [
                                        ['id' => 'o2_1', 'code' => 'A', 'label' => '产品质量'],
                                        ['id' => 'o2_2', 'code' => 'B', 'label' => '服务体验'],
                                        ['id' => 'o2_3', 'code' => 'C', 'label' => '价格'],
                                        ['id' => 'o2_4', 'code' => 'D', 'label' => '其他'],
                                    ],
                                ],
                                [
                                    'id' => 'q3',
                                    'code' => 'Q3',
                                    'type' => 'textarea',
                                    'title' => '如果可以改进一件事，您希望是什么？',
                                    'required' => false,
                                    'sort_order' => 2,
                                    'options' => [],
                                ],
                            ],
                        ],
                    ],
                    'logic' => [],
                    'settings' => [
                        'access_type' => 'public',
                        'show_progress' => true,
                        'allow_save_draft' => false,
                        'success_text' => '<p>感谢您的评价！</p>',
                    ],
                ],
                'created_at' => '2026-01-01 00:00:00',
            ],
        ];
    }
}
