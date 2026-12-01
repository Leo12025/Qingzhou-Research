<?php

use think\migration\Migrator;

class HashRegistrationTokens extends Migrator
{
    public function up()
    {
        $table = $this->table('registration_tokens');
        if (!$table->hasColumn('token_hash')) {
            $table->addColumn('token_hash', 'string', [
                'limit' => 64,
                'null' => true,
                'comment' => '注册令牌 SHA-256 摘要',
            ])->update();

            $this->execute('UPDATE registration_tokens SET token_hash = SHA2(token, 256) WHERE token IS NOT NULL');

            $table = $this->table('registration_tokens');
            $table->changeColumn('token_hash', 'string', ['limit' => 64, 'null' => false])
                ->addIndex(['token_hash'], ['unique' => true, 'name' => 'uk_token_hash'])
                ->update();
        }

        $table = $this->table('registration_tokens');
        if ($table->hasIndexByName('uk_token')) {
            $table->removeIndexByName('uk_token')->update();
        }
        if ($table->hasColumn('token')) {
            $table->changeColumn('token', 'string', [
                'limit' => 64,
                'null' => true,
                'comment' => '已弃用，明文令牌仅在创建时返回',
            ])->update();
            $this->execute('UPDATE registration_tokens SET token = NULL WHERE token IS NOT NULL');
        }
    }

    public function down()
    {
        $table = $this->table('registration_tokens');
        if ($table->hasIndexByName('uk_token_hash')) {
            $table->removeIndexByName('uk_token_hash')->update();
        }
        if ($table->hasColumn('token_hash')) {
            $table->removeColumn('token_hash')->update();
        }

        $table = $this->table('registration_tokens');
        if ($table->hasColumn('token') && !$table->hasIndexByName('uk_token')) {
            $table->addIndex(['token'], ['unique' => true, 'name' => 'uk_token'])->update();
        }
    }
}
