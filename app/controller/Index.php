<?php

namespace app\controller;

use app\BaseController;
use think\Response;

class Index extends BaseController
{
    public function index()
    {
        $file = public_path() . 'static' . DIRECTORY_SEPARATOR . 'home' . DIRECTORY_SEPARATOR . 'index.html';
        $html = is_file($file) ? file_get_contents($file) : '';

        if ($html === false || $html === '') {
            $html = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>轻舟调研</title></head>'
                . '<body><p>首页资源尚未就绪，请稍后重试。</p></body></html>';
        }

        return Response::create($html, 'html', 200);
    }

    public function hello($name = 'ThinkPHP8')
    {
        return 'hello,' . $name;
    }
}
