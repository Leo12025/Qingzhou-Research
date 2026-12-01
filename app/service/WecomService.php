<?php

declare(strict_types=1);

namespace app\service;

use app\exception\ApiException;
use think\facade\Db;

final class WecomService
{
    private const MSG_TYPES = ['invite', 'remind', 'result'];

    public static function isEnabled(int $teamId): bool
    {
        if ($teamId <= 0) {
            return false;
        }

        return (int) Db::table('teams')->where('id', $teamId)->value('wecom_enabled') === 1;
    }

    public static function assertEnabled(int $teamId): void
    {
        if (!self::isEnabled($teamId)) {
            throw ApiException::of('WECOM_DISABLED', '企业微信功能未启用，请联系平台管理员在租户中心开通', 403);
        }
    }

    public static function callback(int $teamId, array $payload): array
    {
        self::assertEnabled($teamId);

        return [
            'team_id' => $teamId,
            'code' => trim((string) ($payload['code'] ?? '')),
            'state' => trim((string) ($payload['state'] ?? '')),
            'callback_url' => self::callbackUrl($teamId),
        ];
    }

    public static function callbackUrl(int $teamId): string
    {
        return rtrim((string) request()->domain(true), '/') . '/api/v1/wecom/callback/' . $teamId;
    }

    public static function config(int $userId, int $teamId): array
    {
        AccessService::assertManager($userId, $teamId);
        return self::configRow($teamId);
    }

    public static function saveConfig(int $userId, int $teamId, array $payload): array
    {
        AccessService::assertManager($userId, $teamId);

        $corpId = trim((string) ($payload['corp_id'] ?? ''));
        if ($corpId === '') {
            throw ApiException::validation('企业 ID 不能为空', ['corp_id' => ['不能为空']]);
        }
        $redirectUri = self::callbackUrl($teamId);

        $existing = Db::table('wecom_configs')->where('team_id', $teamId)->find();
        $secret = trim((string) ($payload['secret'] ?? ''));
        if ($existing === null && $secret === '') {
            throw ApiException::validation('应用 Secret 不能为空', ['secret' => ['不能为空']]);
        }
        $secretEncrypted = $secret !== ''
            ? CryptoService::encrypt($secret, self::appKey())
            : (string) ($existing['secret_encrypted'] ?? '');
        $data = [
            'corp_id' => mb_substr($corpId, 0, 64),
            'agent_id' => trim((string) ($payload['agent_id'] ?? '')) !== ''
                ? mb_substr(trim((string) $payload['agent_id']), 0, 64)
                : null,
            'secret_encrypted' => $secretEncrypted,
            'key_version' => 1,
            'redirect_uri' => mb_substr($redirectUri, 0, 255),
            'corp_name' => mb_substr(trim((string) ($payload['corp_name'] ?? '')), 0, 128),
            'status' => isset($payload['status']) ? ((int) $payload['status'] === 1 ? 1 : 0) : 1,
            'sync_enabled' => isset($payload['sync_enabled']) ? ((int) $payload['sync_enabled'] === 1 ? 1 : 0) : 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($existing === null) {
            $data['team_id'] = $teamId;
            $data['created_at'] = $data['updated_at'];
            Db::table('wecom_configs')->insert($data);
        } else {
            Db::table('wecom_configs')->where('id', (int) $existing['id'])->update($data);
        }
        self::audit($userId, $teamId, 'wecom_config_saved', ['corp_id' => $data['corp_id']]);

        return self::configRow($teamId);
    }

    public static function departments(int $teamId): array
    {
        return Db::table('org_departments')
            ->field('id,team_id,corp_id,external_dept_id,name,parent_external_id,sort_order,synced_at')
            ->where('team_id', $teamId)
            ->order('sort_order', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();
    }

    public static function importDirectory(int $userId, int $teamId, array $payload): array
    {
        AccessService::assertManager($userId, $teamId);
        $config = self::activeConfig($teamId);
        $corpId = trim((string) ($payload['corp_id'] ?? '')) !== ''
            ? trim((string) $payload['corp_id'])
            : (string) $config['corp_id'];
        if ($corpId === '') {
            throw ApiException::validation('缺少企业 ID', ['corp_id' => ['不能为空']]);
        }

        $rawDepartments = $payload['departments'] ?? [];
        $rawMembers = $payload['members'] ?? [];
        if (!is_array($rawDepartments) || !is_array($rawMembers)) {
            throw ApiException::validation('departments 与 members 必须是数组');
        }

        $now = date('Y-m-d H:i:s');
        $departmentMap = [];
        $departmentCount = 0;
        foreach ($rawDepartments as $row) {
            if (!is_array($row)) {
                continue;
            }
            $externalId = trim((string) ($row['external_dept_id'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            if ($externalId === '' || $name === '') {
                continue;
            }
            $existing = Db::table('org_departments')
                ->where('corp_id', $corpId)
                ->where('external_dept_id', $externalId)
                ->find();
            $data = [
                'name' => mb_substr($name, 0, 128),
                'parent_external_id' => isset($row['parent_external_id'])
                    ? mb_substr(trim((string) $row['parent_external_id']), 0, 64)
                    : null,
                'sort_order' => (int) ($row['sort_order'] ?? 0),
                'synced_at' => $now,
            ];
            if ($existing === null) {
                $data['team_id'] = $teamId;
                $data['corp_id'] = $corpId;
                $data['external_dept_id'] = mb_substr($externalId, 0, 64);
                $id = (int) Db::table('org_departments')->insertGetId($data);
            } else {
                $id = (int) $existing['id'];
                Db::table('org_departments')->where('id', $id)->update($data);
            }
            $departmentMap[$externalId] = $id;
            $departmentCount++;
        }

        $memberCount = 0;
        foreach ($rawMembers as $row) {
            if (!is_array($row)) {
                continue;
            }
            $externalDeptId = trim((string) ($row['external_dept_id'] ?? ''));
            $wechatUserId = trim((string) ($row['wechat_userid'] ?? ''));
            $userId = (int) ($row['user_id'] ?? 0);
            if (!isset($departmentMap[$externalDeptId]) || $wechatUserId === '' || $userId <= 0) {
                continue;
            }
            $departmentId = $departmentMap[$externalDeptId];
            $existingMember = Db::table('org_department_members')
                ->where('department_id', $departmentId)
                ->where('user_id', $userId)
                ->find();
            if ($existingMember === null) {
                Db::table('org_department_members')->insert([
                    'department_id' => $departmentId,
                    'user_id' => $userId,
                    'source' => 'wecom',
                    'synced_at' => $now,
                ]);
            } else {
                Db::table('org_department_members')->where('department_id', $departmentId)
                    ->where('user_id', $userId)
                    ->update(['source' => 'wecom', 'synced_at' => $now]);
            }

            $identity = Db::table('user_identities')
                ->where('team_id', $teamId)
                ->where('corp_id', $corpId)
                ->where('wechat_userid', $wechatUserId)
                ->where('status', 1)
                ->find();
            if ($identity === null) {
                Db::table('user_identities')->insert([
                    'team_id' => $teamId,
                    'user_id' => $userId,
                    'provider' => 'wecom',
                    'corp_id' => $corpId,
                    'wechat_userid' => mb_substr($wechatUserId, 0, 128),
                    'unionid' => isset($row['unionid']) ? mb_substr(trim((string) $row['unionid']), 0, 128) : null,
                    'status' => 1,
                    'bound_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                Db::table('user_identities')->where('id', (int) $identity['id'])->update([
                    'user_id' => $userId,
                    'updated_at' => $now,
                ]);
            }
            $memberCount++;
        }

        Db::table('wecom_configs')->where('team_id', $teamId)->update([
            'last_sync_at' => $now,
            'updated_at' => $now,
        ]);
        self::audit($userId, $teamId, 'wecom_directory_imported', [
            'departments' => $departmentCount,
            'members' => $memberCount,
        ]);

        return ['departments' => $departmentCount, 'members' => $memberCount, 'synced_at' => $now];
    }

    public static function members(int $teamId): array
    {
        return Db::table('user_identities')
            ->join('users', 'users.id=user_identities.user_id')
            ->field(
                'user_identities.id,user_identities.team_id,user_identities.user_id,'
                . 'user_identities.provider,user_identities.corp_id,user_identities.wechat_userid,'
                . 'user_identities.unionid,user_identities.status,user_identities.bound_at,'
                . 'users.username,users.real_name'
            )
            ->where('user_identities.team_id', $teamId)
            ->where('user_identities.provider', 'wecom')
            ->order('user_identities.id', 'desc')
            ->select()
            ->toArray();
    }

    public static function bindMember(int $userId, int $teamId, array $payload): array
    {
        AccessService::assertManager($userId, $teamId);
        $config = self::activeConfig($teamId);
        $targetUserId = (int) ($payload['user_id'] ?? 0);
        $wechatUserId = trim((string) ($payload['wechat_userid'] ?? ''));
        if ($targetUserId <= 0 || $wechatUserId === '') {
            throw ApiException::validation('平台用户与企微 UserID 不能为空');
        }
        if (!AccessService::teamRoleAtLeast($targetUserId, $teamId, 'viewer')) {
            throw ApiException::validation('平台用户不属于当前团队', ['user_id' => ['无效']]);
        }

        $now = date('Y-m-d H:i:s');
        $existing = Db::table('user_identities')
            ->where('team_id', $teamId)
            ->where('corp_id', $config['corp_id'])
            ->where('wechat_userid', $wechatUserId)
            ->where('status', 1)
            ->find();
        if ($existing !== null) {
            throw ApiException::validation('该企微 UserID 已绑定', ['wechat_userid' => ['重复绑定']]);
        }

        $id = (int) Db::table('user_identities')->insertGetId([
            'team_id' => $teamId,
            'user_id' => $targetUserId,
            'provider' => 'wecom',
            'corp_id' => $config['corp_id'],
            'wechat_userid' => mb_substr($wechatUserId, 0, 128),
            'unionid' => isset($payload['unionid']) ? mb_substr(trim((string) $payload['unionid']), 0, 128) : null,
            'status' => 1,
            'bound_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::audit($userId, $teamId, 'wecom_member_bound', ['id' => $id, 'user_id' => $targetUserId]);

        return ['id' => $id, 'user_id' => $targetUserId, 'wechat_userid' => $wechatUserId];
    }

    public static function unbindMember(int $userId, int $teamId, int $id): array
    {
        AccessService::assertManager($userId, $teamId);
        $row = Db::table('user_identities')->where('id', $id)->where('team_id', $teamId)->find();
        if ($row === null) {
            throw ApiException::of('NOT_FOUND', '企微成员绑定不存在', 404);
        }
        Db::table('user_identities')->where('id', $id)->update([
            'status' => 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        self::audit($userId, $teamId, 'wecom_member_unbound', ['id' => $id]);

        return ['id' => $id, 'status' => 0];
    }

    public static function messages(int $teamId, array $query): array
    {
        $db = Db::table('wecom_messages')
            ->join('surveys', 'surveys.id=wecom_messages.survey_id', 'LEFT')
            ->field(
                'wecom_messages.id,wecom_messages.team_id,wecom_messages.survey_id,'
                . 'wecom_messages.department_id,wecom_messages.user_id,wecom_messages.msg_type,'
                . 'wecom_messages.template_code,wecom_messages.content_json,wecom_messages.status,'
                . 'wecom_messages.attempts,wecom_messages.error_msg,wecom_messages.sent_at,'
                . 'wecom_messages.created_at,surveys.title AS survey_title'
            )
            ->where('wecom_messages.team_id', $teamId);

        $status = trim((string) ($query['status'] ?? ''));
        if (in_array($status, ['pending', 'sent', 'failed'], true)) {
            $db->where('wecom_messages.status', $status);
        }

        return $db->order('wecom_messages.id', 'desc')->limit(100)->select()->toArray();
    }

    public static function queueMessage(int $userId, int $teamId, array $payload): array
    {
        AccessService::assertManager($userId, $teamId);
        self::activeConfig($teamId);

        $msgType = trim((string) ($payload['msg_type'] ?? ''));
        if (!in_array($msgType, self::MSG_TYPES, true)) {
            throw ApiException::validation('消息类型无效', ['msg_type' => ['可选值：' . implode('/', self::MSG_TYPES)]]);
        }
        $templateCode = trim((string) ($payload['template_code'] ?? $msgType));
        if ($templateCode === '') {
            throw ApiException::validation('模板编码不能为空', ['template_code' => ['不能为空']]);
        }
        $surveyId = (int) ($payload['survey_id'] ?? 0);
        $departmentId = (int) ($payload['department_id'] ?? 0);
        $targetUserId = (int) ($payload['user_id'] ?? 0);
        if ($surveyId <= 0 || ($departmentId <= 0 && $targetUserId <= 0)) {
            throw ApiException::validation('请选择问卷以及投放部门或成员');
        }
        $survey = Db::table('surveys')->where('id', $surveyId)->where('team_id', $teamId)->whereNull('deleted_at')->find();
        if ($survey === null) {
            throw ApiException::validation('问卷不存在', ['survey_id' => ['无效']]);
        }

        $identityQuery = Db::table('user_identities')
            ->where('team_id', $teamId)
            ->where('provider', 'wecom')
            ->where('status', 1);
        if ($targetUserId > 0) {
            $recipientIds = [$targetUserId];
        } else {
            $memberRows = Db::table('org_department_members')
                ->where('department_id', $departmentId)
                ->field('user_id')
                ->select()
                ->toArray();
            $recipientIds = array_map(static function (array $row): int {
                return (int) $row['user_id'];
            }, $memberRows);
        }
        if ($recipientIds === []) {
            throw ApiException::validation('未找到部门成员', ['department_id' => ['无有效成员']]);
        }
        $identityQuery->whereIn('user_id', $recipientIds);
        $identities = $identityQuery->select()->toArray();
        if ($identities === []) {
            throw ApiException::validation('未找到已绑定的企微成员', ['recipient' => ['无有效成员']]);
        }

        $content = trim((string) ($payload['content'] ?? ''));
        if ($content === '') {
            $content = '您有一份新的调研问卷待处理：' . (string) $survey['title'];
        }
        $channelId = null;
        if ($msgType === 'invite' && $departmentId > 0) {
            $code = 'wecom_' . substr(bin2hex(random_bytes(6)), 0, 12);
            $channelId = (int) Db::table('channels')->insertGetId([
                'survey_id' => $surveyId,
                'code' => $code,
                'name' => mb_substr((string) ($payload['channel_name'] ?? '企微投放'), 0, 128),
                'type' => 'wecom',
                'extra_json' => self::encode(['department_id' => $departmentId]),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $now = date('Y-m-d H:i:s');
        $ids = [];
        foreach ($identities as $identity) {
            $inviteToken = null;
            if ($msgType === 'invite') {
                $inviteToken = bin2hex(random_bytes(16));
                Db::table('invitations')->insert([
                    'survey_id' => $surveyId,
                    'channel_id' => $channelId,
                    'target_type' => 'wecom',
                    'target' => mb_substr((string) $identity['wechat_userid'], 0, 128),
                    'token' => $inviteToken,
                    'status' => 'pending',
                    'created_at' => $now,
                ]);
            }
            $link = '/s/' . $survey['share_hash'];
            if ($channelId !== null) {
                $link .= '?channel=' . $channelId;
            }
            if ($inviteToken !== null) {
                $link .= (strpos($link, '?') === false ? '?' : '&') . 'invite=' . $inviteToken;
            }
            $ids[] = (int) Db::table('wecom_messages')->insertGetId([
                'team_id' => $teamId,
                'survey_id' => $surveyId,
                'invitation_id' => null,
                'department_id' => $departmentId > 0 ? $departmentId : null,
                'user_id' => (int) $identity['user_id'],
                'msg_type' => $msgType,
                'template_code' => mb_substr($templateCode, 0, 64),
                'content_json' => self::encode([
                    'content' => mb_substr($content, 0, 1000),
                    'link' => $link,
                    'wechat_userid' => (string) $identity['wechat_userid'],
                    'survey_title' => (string) $survey['title'],
                ]),
                'status' => 'pending',
                'attempts' => 0,
                'error_msg' => null,
                'sent_at' => null,
                'created_at' => $now,
            ]);
        }

        self::audit($userId, $teamId, 'wecom_message_queued', [
            'msg_type' => $msgType,
            'survey_id' => $surveyId,
            'count' => count($ids),
        ]);

        return ['created' => count($ids), 'ids' => $ids];
    }

    public static function send(int $userId, int $teamId, int $id): array
    {
        AccessService::assertManager($userId, $teamId);
        $message = Db::table('wecom_messages')->where('id', $id)->where('team_id', $teamId)->find();
        if ($message === null) {
            throw ApiException::of('NOT_FOUND', '消息任务不存在', 404);
        }
        if ((string) $message['status'] === 'sent') {
            throw ApiException::surveyStateConflict('消息已发送');
        }

        $config = self::activeConfig($teamId);
        $secret = CryptoService::decrypt((string) $config['secret_encrypted'], self::appKey());
        $tokenResult = self::httpJson(
            'https://qyapi.weixin.qq.com/cgi-bin/gettoken?corpid='
            . rawurlencode((string) $config['corp_id'])
            . '&corpsecret=' . rawurlencode($secret)
        );
        if (($tokenResult['errcode'] ?? 0) !== 0 || empty($tokenResult['access_token'])) {
            $error = '获取 access_token 失败：' . (string) ($tokenResult['errmsg'] ?? '未知错误');
            self::markFailed($id, $error);
            return ['id' => $id, 'status' => 'failed', 'error' => $error];
        }

        $identity = Db::table('user_identities')
            ->where('team_id', $teamId)
            ->where('user_id', (int) $message['user_id'])
            ->where('provider', 'wecom')
            ->where('status', 1)
            ->find();
        if ($identity === null) {
            $error = '企微成员绑定不存在';
            self::markFailed($id, $error);
            return ['id' => $id, 'status' => 'failed', 'error' => $error];
        }

        $content = self::decodeArray($message['content_json'] ?? null);
        $text = (string) ($content['content'] ?? '您有一份新的调研任务');
        if (isset($content['link']) && (string) $content['link'] !== '') {
            $text .= "\n" . (string) $content['link'];
        }
        $sendResult = self::httpJson(
            'https://qyapi.weixin.qq.com/cgi-bin/message/send?access_token='
            . rawurlencode((string) $tokenResult['access_token']),
            [
                'touser' => (string) $identity['wechat_userid'],
                'msgtype' => 'text',
                'agentid' => (int) ($config['agent_id'] ?? 0),
                'text' => ['content' => mb_substr($text, 0, 2048)],
                'safe' => 0,
            ]
        );
        if (($sendResult['errcode'] ?? 0) !== 0) {
            $error = '企微发送失败：' . (string) ($sendResult['errmsg'] ?? '未知错误');
            self::markFailed($id, $error);
            return ['id' => $id, 'status' => 'failed', 'error' => $error];
        }

        Db::table('wecom_messages')->where('id', $id)->update([
            'status' => 'sent',
            'attempts' => (int) ($message['attempts'] ?? 0) + 1,
            'error_msg' => null,
            'sent_at' => date('Y-m-d H:i:s'),
        ]);
        self::audit($userId, $teamId, 'wecom_message_sent', ['id' => $id]);

        return ['id' => $id, 'status' => 'sent'];
    }

    private static function markFailed(int $id, string $error): void
    {
        Db::table('wecom_messages')->where('id', $id)->update([
            'status' => 'failed',
            'attempts' => Db::raw('attempts+1'),
            'error_msg' => mb_substr($error, 0, 500),
            'sent_at' => null,
        ]);
    }

    private static function configRow(int $teamId): array
    {
        $row = Db::table('wecom_configs')->where('team_id', $teamId)->find();
        $callbackUrl = self::callbackUrl($teamId);
        if ($row === null) {
            return [
                'corp_id' => '',
                'agent_id' => '',
                'corp_name' => '',
                'redirect_uri' => $callbackUrl,
                'callback_url' => $callbackUrl,
                'wecom_enabled' => self::isEnabled($teamId),
                'status' => 0,
                'sync_enabled' => 0,
                'last_sync_at' => null,
                'secret_configured' => false,
            ];
        }

        return [
            'corp_id' => (string) $row['corp_id'],
            'agent_id' => (string) ($row['agent_id'] ?? ''),
            'corp_name' => (string) ($row['corp_name'] ?? ''),
            'redirect_uri' => $callbackUrl,
            'callback_url' => $callbackUrl,
            'wecom_enabled' => self::isEnabled($teamId),
            'status' => (int) ($row['status'] ?? 0),
            'sync_enabled' => (int) ($row['sync_enabled'] ?? 0),
            'last_sync_at' => $row['last_sync_at'] ?? null,
            'secret_configured' => (string) ($row['secret_encrypted'] ?? '') !== '',
        ];
    }

    private static function activeConfig(int $teamId): array
    {
        $row = Db::table('wecom_configs')->where('team_id', $teamId)->where('status', 1)->find();
        if ($row === null) {
            throw ApiException::validation('请先配置并启用企业微信应用');
        }
        return is_array($row) ? $row : $row->toArray();
    }

    private static function httpJson(string $url, ?array $body = null): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return ['errcode' => -1, 'errmsg' => '无法初始化 HTTP 客户端'];
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
        ];
        if ($body !== null) {
            $payload = self::encode($body);
            $options[CURLOPT_CUSTOMREQUEST] = 'POST';
            $options[CURLOPT_POSTFIELDS] = $payload;
            $options[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
        }
        curl_setopt_array($handle, $options);
        $response = curl_exec($handle);
        $error = curl_error($handle);
        if (PHP_VERSION_ID < 80000) {
            curl_close($handle);
        }
        if ($response === false) {
            return ['errcode' => -1, 'errmsg' => $error !== '' ? $error : '请求失败'];
        }
        $decoded = json_decode((string) $response, true);

        return is_array($decoded) ? $decoded : ['errcode' => -1, 'errmsg' => '企微接口返回格式错误'];
    }

    private static function decodeArray(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : (is_array($value) ? $value : []);
        return is_array($decoded) ? $decoded : [];
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function appKey(): string
    {
        return (string) setting('APP_KEY', '');
    }

    private static function audit(int $userId, int $teamId, string $action, array $detail): void
    {
        Db::table('operation_logs')->insert([
            'user_id' => $userId,
            'survey_id' => null,
            'action' => $action,
            'target' => 'team:' . $teamId,
            'detail_json' => self::encode($detail),
            'ip' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
