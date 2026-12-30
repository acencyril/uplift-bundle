<?php

// Uplift 采纳项：adoption.<id>.title 和 adoption.<id>.summary（翻译域 "uplift"）。
return [
    'adoption.map-request.title' => '把请求映射为带类型的参数',
    'adoption.map-request.summary' => '自 Symfony 6.3 起，#[MapRequestPayload]、#[MapQueryString] 和 #[MapQueryParameter] 可以把请求体和查询字符串转换成带类型、经过校验的控制器参数，不必再手工写 json_decode($request->getContent()) 或 $request->query->get()。',
    'adoption.as-command.title' => '用 #[AsCommand] 给命令命名',
    'adoption.as-command.summary' => '自 Symfony 5.3 起，#[AsCommand] 属性可以给命令设置名称和说明，并保持命令的惰性加载。它所替代的静态属性 $defaultName 和 $defaultDescription 已自 Symfony 6.1 起被弃用。',
    'adoption.readonly-promotion.title' => 'readonly 提升属性（实验性，需主动启用）',
    'adoption.readonly-promotion.summary' => '自 PHP 8.1 起，属性可以声明为 readonly：只在构造函数中写入一次，并由 PHP 强制保证。在构造函数中提升、之后从不改写的依赖可以这样声明。实验性：通过反射写入属性的代码（Serializer、Form、数据填充器）会在运行时出错，因此只有设置 UPLIFT_ADOPT_OPT_IN=readonly-promotion 时才会查找这类改动。',
    'adoption.lock-attribute.title' => '给控制器动作加锁属性（实验性）',
    'adoption.lock-attribute.summary' => '示例采纳项，尚未确认：一个可以在控制器动作周围加锁的属性，不必再手工用 LockFactory 写 createLock()、acquire() 和 release()。它的软件包、版本和 API 都有待确认；它永远不会被自动应用。',
];
