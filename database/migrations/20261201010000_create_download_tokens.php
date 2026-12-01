<?php

use think\migration\Migrator;

class CreateDownloadTokens extends Migrator
{
    public function up()
    {
        $this->table('download_tokens', [
            'id' => false,
            'primary_key' => ['id'],
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_general_ci',
            'comment' => '一次性下载凭证表',
        ])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false, 'null' => false])
            ->addColumn('token_hash', 'string', ['limit' => 64, 'null' => false, 'comment' => '签名凭证 SHA-256'])
            ->addColumn('attachment_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('team_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('expires_at', 'timestamp', ['null' => false])
            ->addColumn('used_at', 'timestamp', ['null' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['token_hash'], ['unique' => true, 'name' => 'uk_download_token'])
            ->addIndex(['attachment_id'], ['name' => 'idx_download_attachment'])
            ->addIndex(['expires_at'], ['name' => 'idx_download_expire'])
            ->create();
    }

    public function down()
    {
        $this->dropTable('download_tokens');
    }
}
