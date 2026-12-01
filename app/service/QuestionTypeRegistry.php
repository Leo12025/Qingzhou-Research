<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;

final class QuestionTypeRegistry
{
    public const EXAM_TYPES = [
        'true_false' => 1,
        'blank_fill' => 1,
        'essay' => 1,
        'exam_file' => 1,
        'calculation' => 1,
    ];

    public const TYPES = [
        'single_choice'   => ['name' => '单选题', 'priority' => 'P0', 'answer' => true],
        'multiple_choice' => ['name' => '多选题', 'priority' => 'P0', 'answer' => true],
        'dropdown'        => ['name' => '下拉题', 'priority' => 'P0', 'answer' => true],
        'list'            => ['name' => '列表题', 'priority' => 'P0', 'answer' => true],
        'text'            => ['name' => '单行填空', 'priority' => 'P0', 'answer' => true],
        'textarea'        => ['name' => '多行填空', 'priority' => 'P0', 'answer' => true],
        'multi_text'      => ['name' => '多项填空', 'priority' => 'P0', 'answer' => true],
        'phone'           => ['name' => '手机号', 'priority' => 'P0', 'answer' => true],
        'id_card'         => ['name' => '身份证号', 'priority' => 'P0', 'answer' => true],
        'email'           => ['name' => '邮箱', 'priority' => 'P0', 'answer' => true],
        'number'          => ['name' => '数字题', 'priority' => 'P0', 'answer' => true],
        'date'            => ['name' => '日期题', 'priority' => 'P0', 'answer' => true],
        'datetime'        => ['name' => '日期时间题', 'priority' => 'P0', 'answer' => true],
        'time'            => ['name' => '时间题', 'priority' => 'P1', 'answer' => true],
        'rating'          => ['name' => '单一打分/量表', 'priority' => 'P0', 'answer' => true],
        'matrix_single'   => ['name' => '矩阵单选', 'priority' => 'P0', 'answer' => true],
        'matrix_multiple' => ['name' => '矩阵多选', 'priority' => 'P0', 'answer' => true],
        'matrix_rating'   => ['name' => '多项打分/矩阵量表', 'priority' => 'P0', 'answer' => true],
        'ranking'         => ['name' => '排序题', 'priority' => 'P0', 'answer' => true],
        'percentage'      => ['name' => '比重题', 'priority' => 'P0', 'answer' => true],
        'slider'          => ['name' => '滑动条', 'priority' => 'P1', 'answer' => true],
        'rich_text'       => ['name' => '富文本图文混排', 'priority' => 'P0', 'answer' => true],
        'file_upload'     => ['name' => '图片/文件上传', 'priority' => 'P0', 'answer' => true],
        'image_choice'    => ['name' => '图片选择', 'priority' => 'P1', 'answer' => true],
        'address'         => ['name' => '省市区', 'priority' => 'P0', 'answer' => true],
        'signature'       => ['name' => '手写签名', 'priority' => 'P1', 'answer' => true],
        'url'             => ['name' => '网址题', 'priority' => 'P1', 'answer' => true],
        'true_false'      => ['name' => '判断题（考试）', 'priority' => 'P0', 'answer' => true],
        'blank_fill'      => ['name' => '填空判分题（考试）', 'priority' => 'P0', 'answer' => true],
        'essay'           => ['name' => '简答题（考试）', 'priority' => 'P0', 'answer' => true],
        'exam_file'       => ['name' => '附件作答（考试）', 'priority' => 'P1', 'answer' => true],
        'calculation'     => ['name' => '计算题', 'priority' => 'P2', 'answer' => true],
        'maxdiff'         => ['name' => 'MaxDiff', 'priority' => 'P2', 'answer' => true],
        'statement'       => ['name' => '说明文本', 'priority' => 'P0', 'answer' => false],
        'page_break'      => ['name' => '分页符', 'priority' => 'P0', 'answer' => false],
    ];

    public static function all(): array
    {
        return self::TYPES;
    }

    public static function isSupported(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    public static function isExamType(string $type): bool
    {
        return isset(self::EXAM_TYPES[$type]);
    }

    public static function producesAnswer(string $type): bool
    {
        return (bool) (self::TYPES[$type]['answer'] ?? false);
    }

    public static function assertSupported(string $type, string $field): void
    {
        if (!self::isSupported($type)) {
            throw ApiException::validation('题型不受支持', [
                $field => ['不支持的题型：' . $type],
            ]);
        }
    }
}
