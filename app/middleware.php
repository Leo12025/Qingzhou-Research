<?php
// 全局中间件定义文件
return [
    // 跨域预检与响应头
    \app\middleware\Cors::class,
    // 全局请求追踪 ID
    \app\middleware\TraceId::class,
    // 全局请求缓存
    // \think\middleware\CheckRequestCache::class,
    // 多语言加载
    // \think\middleware\LoadLangPack::class,
    // Session初始化
    // \think\middleware\SessionInit::class
];
