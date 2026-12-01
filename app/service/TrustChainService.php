<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;

final class TrustChainService
{
    private const ZERO_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public static function chain(int $teamId, int $surveyId): array
    {
        self::survey($teamId, $surveyId);
        $rows = Db::table('trust_chain_blocks')
            ->where('survey_id', $surveyId)
            ->order('block_index', 'asc')
            ->select()
            ->toArray();
        $blocks = array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'block_index' => (int) $row['block_index'],
                'block_type' => (string) $row['block_type'],
                'ref_id' => (int) $row['ref_id'],
                'prev_hash' => (string) $row['prev_hash'],
                'payload_hash' => (string) $row['payload_hash'],
                'block_hash' => (string) $row['block_hash'],
                'nonce' => (int) $row['nonce'],
                'payload' => json_decode((string) $row['payload_json'], true),
                'occurred_at' => $row['occurred_at'] ?? null,
                'created_at' => $row['created_at'] ?? null,
            ];
        }, $rows);

        $anchors = Db::table('trust_chain_roots')
            ->where('survey_id', $surveyId)
            ->order('id', 'desc')
            ->select()
            ->toArray();

        return [
            'survey_id' => $surveyId,
            'valid' => self::verify($blocks),
            'block_count' => count($blocks),
            'root_hash' => $blocks !== [] ? (string) $blocks[count($blocks) - 1]['block_hash'] : self::ZERO_HASH,
            'blocks' => $blocks,
            'anchors' => $anchors,
        ];
    }

    public static function ensureGenesis(int $surveyId, array $payload = []): ?array
    {
        $last = Db::table('trust_chain_blocks')
            ->where('survey_id', $surveyId)
            ->order('block_index', 'desc')
            ->find();
        if ($last !== null) {
            return null;
        }

        Db::startTrans();
        try {
            $last = Db::table('trust_chain_blocks')
                ->where('survey_id', $surveyId)
                ->order('block_index', 'desc')
                ->find();
            $block = $last === null
                ? self::createBlock($surveyId, 'genesis', 0, $payload, date('Y-m-d H:i:s'))
                : null;
            Db::commit();
            return $block;
        } catch (\Throwable $exception) {
            Db::rollback();
            throw $exception;
        }
    }

    public static function appendAnswer(int $surveyId, int $recordId, array $payload): ?array
    {
        $exists = Db::table('trust_chain_blocks')
            ->where('survey_id', $surveyId)
            ->where('block_type', 'answer')
            ->where('ref_id', $recordId)
            ->find();
        if ($exists !== null) {
            return null;
        }

        Db::startTrans();
        try {
            $last = Db::table('trust_chain_blocks')
                ->where('survey_id', $surveyId)
                ->order('block_index', 'desc')
                ->find();
            if ($last === null) {
                self::createBlock($surveyId, 'genesis', 0, ['reason' => 'answer_chain_init'], date('Y-m-d H:i:s'));
            }
            $block = self::createBlock(
                $surveyId,
                'answer',
                $recordId,
                array_merge(['record_id' => $recordId], $payload),
                (string) ($payload['submitted_at'] ?? date('Y-m-d H:i:s'))
            );
            Db::commit();
            return $block;
        } catch (\Throwable $exception) {
            Db::rollback();
            throw $exception;
        }
    }

    public static function anchor(
        int $userId,
        int $teamId,
        int $surveyId,
        array $payload
    ): array {
        self::survey($teamId, $surveyId);
        $anchorType = trim((string) ($payload['anchor_type'] ?? ''));
        if ($anchorType === '') {
            $anchorType = (string) PlatformSettingsService::aiConfig($teamId)['trust_method'];
        }
        if (!in_array($anchorType, ['object_storage', 'email', 'worm', 'chain'], true)) {
            throw ApiException::validation('存证类型无效', [
                'anchor_type' => ['可选值：object_storage/email/worm/chain'],
            ]);
        }
        $anchorRef = trim((string) ($payload['anchor_ref'] ?? ''));
        if ($anchorRef === '') {
            throw ApiException::validation('存证引用不能为空', ['anchor_ref' => ['不能为空']]);
        }

        $result = self::chain($teamId, $surveyId);
        $rootHash = (string) $result['root_hash'];
        if ($rootHash === self::ZERO_HASH) {
            throw ApiException::surveyStateConflict('可信链尚无区块，无法存证');
        }
        $duplicate = Db::table('trust_chain_roots')
            ->where('survey_id', $surveyId)
            ->where('root_hash', $rootHash)
            ->find();
        if ($duplicate !== null) {
            throw ApiException::of('CONFLICT', '当前链根哈希已存证', 409);
        }

        $anchoredAt = date('Y-m-d H:i:s');
        Db::startTrans();
        try {
            $block = self::createBlock($surveyId, 'root', 0, [
                'root_hash' => $rootHash,
                'anchor_type' => $anchorType,
                'anchor_ref' => mb_substr($anchorRef, 0, 500),
                'anchored_at' => $anchoredAt,
            ], $anchoredAt);
            Db::table('trust_chain_roots')->insert([
                'survey_id' => $surveyId,
                'root_hash' => $rootHash,
                'block_index' => (int) $block['block_index'],
                'anchor_type' => $anchorType,
                'anchor_ref' => mb_substr($anchorRef, 0, 500),
                'anchored_at' => $anchoredAt,
            ]);
            Db::commit();
        } catch (\Throwable $exception) {
            Db::rollback();
            throw $exception;
        }

        Db::table('operation_logs')->insert([
            'user_id' => $userId,
            'survey_id' => $surveyId,
            'action' => 'trust_chain_anchored',
            'target' => 'survey:' . $surveyId,
            'detail_json' => json_encode([
                'root_hash' => $rootHash,
                'anchor_type' => $anchorType,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'ip' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return [
            'root_hash' => $rootHash,
            'anchor_type' => $anchorType,
            'anchored_at' => $anchoredAt,
            'block' => $block,
        ];
    }

    private static function createBlock(
        int $surveyId,
        string $blockType,
        int $refId,
        array $payload,
        string $occurredAt
    ): array {
        $last = Db::table('trust_chain_blocks')
            ->where('survey_id', $surveyId)
            ->order('block_index', 'desc')
            ->find();
        $blockIndex = $last === null ? 0 : (int) $last['block_index'] + 1;
        $prevHash = $last === null ? self::ZERO_HASH : (string) $last['block_hash'];
        $canonical = self::canonical($payload);
        $payloadHash = hash('sha256', $canonical);
        $nonce = 0;
        while (true) {
            $blockHash = self::blockHash($blockIndex, $prevHash, $payloadHash, $nonce, $occurredAt);
            if (str_starts_with($blockHash, '00') || $nonce >= 10000) {
                break;
            }
            $nonce++;
        }

        $id = (int) Db::table('trust_chain_blocks')->insertGetId([
            'survey_id' => $surveyId,
            'block_index' => $blockIndex,
            'block_type' => $blockType,
            'ref_id' => $refId,
            'prev_hash' => $prevHash,
            'payload_hash' => $payloadHash,
            'block_hash' => $blockHash,
            'nonce' => $nonce,
            'payload_json' => $canonical,
            'occurred_at' => $occurredAt,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return [
            'id' => $id,
            'survey_id' => $surveyId,
            'block_index' => $blockIndex,
            'block_type' => $blockType,
            'ref_id' => $refId,
            'prev_hash' => $prevHash,
            'payload_hash' => $payloadHash,
            'block_hash' => $blockHash,
            'nonce' => $nonce,
            'payload_json' => $canonical,
            'occurred_at' => $occurredAt,
        ];
    }

    private static function blockHash(
        int $blockIndex,
        string $prevHash,
        string $payloadHash,
        int $nonce,
        string $occurredAt
    ): string {
        return hash('sha256', $blockIndex . '|' . $prevHash . '|' . $payloadHash . '|' . $nonce . '|' . $occurredAt);
    }

    private static function canonical(array $payload): string
    {
        ksort($payload);
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function verify(array $blocks): bool
    {
        if ($blocks === []) {
            return true;
        }
        $prevHash = self::ZERO_HASH;
        foreach ($blocks as $index => $block) {
            if ((int) $block['block_index'] !== $index || (string) $block['prev_hash'] !== $prevHash) {
                return false;
            }
            $payload = $block['payload'];
            if (!is_array($payload)) {
                return false;
            }
            if (hash('sha256', self::canonical($payload)) !== (string) $block['payload_hash']) {
                return false;
            }
            $expected = self::blockHash(
                $index,
                $prevHash,
                (string) $block['payload_hash'],
                (int) $block['nonce'],
                substr((string) $block['occurred_at'], 0, 19)
            );
            if (!hash_equals($expected, (string) $block['block_hash'])) {
                return false;
            }
            if (!str_starts_with((string) $block['block_hash'], '00')) {
                return false;
            }
            $prevHash = (string) $block['block_hash'];
        }

        return true;
    }

    private static function survey(int $teamId, int $surveyId): array
    {
        $row = Db::table('surveys')
            ->where('id', $surveyId)
            ->where('team_id', $teamId)
            ->whereNull('deleted_at')
            ->find();
        if ($row === null) {
            throw ApiException::of('NOT_FOUND', '问卷不存在', 404);
        }

        return is_array($row) ? $row : $row->toArray();
    }
}
