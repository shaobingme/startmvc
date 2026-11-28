<?php
/**
 * StartMVC超轻量级PHP开发框架
 *
 * @author    Shao Bing QQ858292510
 * @copyright Copyright (c) 2020-2022
 * @license   StartMVC 遵循Apache2开源协议发布，需保留开发者信息。
 * @link      http://startmvc.com
 */

/*
自定义路由配置（唯一的路由定义文件，流式 API 写法）

Router::get('/', 'Home/Index/index');
Router::post('/login', 'Home/User/login');
Router::put('/user/:id', 'Home/User/update');   // 另有 post/put/patch/delete/any

// 路由组：统一前缀 + 中间件（中间件用 config/middleware.php 中的别名或完整类名）
Router::group(['prefix' => 'admin', 'middleware' => ['auth']], function() {
    Router::get('/dashboard', 'Admin/Index/dashboard');
});

// RESTful资源路由：一行生成 index/create/store/show/edit/update/destroy 7条路由
Router::resource('/article', 'Home/Article');

// 闭包路由，匹配参数按序传入
Router::get('/welcome/:name', function($name) {
    return 'hello ' . $name;
});

// 单条路由应用中间件
Router::get('/admin/setting', 'Admin/Index/setting', ['log']);

说明：
- 占位符：:id/:num/:slug/:alpha/:alphanum/:any（Router::pattern 可自定义），
  匹配参数按序传入目标方法
- 优先级：精确匹配 > 占位符模式
- URL后缀（如 .html）在路由匹配前自动剥离，规则中无需写后缀

性能：
- 静态路由（不含占位符）走哈希表精确匹配，不产生正则开销；
  含占位符的路由在本文件加载时一次性编译为正则，匹配阶段只做 preg_match
- 编译结果缓存在 runtime/cache/routes.php：改本文件后缓存自动失效重建，
  升级框架版本同样会失效。开关见 config/common.php 的 route_cache
- 本文件中如出现闭包路由（不可序列化），路由缓存会自动跳过，不影响功能
- 需要强制重建缓存时调用 Router::clearCache()，或直接删除 runtime/cache/routes.php

提示：php startmvc.php upgrade:check 可静态扫描项目里的旧版写法
*/
