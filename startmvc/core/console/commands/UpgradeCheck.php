<?php
/**
 * StartMVC超轻量级PHP开发框架
 *
 * @author	Shao Bing QQ858292510
 * @copyright Copyright (c) 2020-2022
 * @license   StartMVC 遵循Apache2开源协议发布，需保留开发者信息。
 * @link	  http://startmvc.com
 */

namespace startmvc\core\console\commands;

use startmvc\core\console\Command;

/**
 * 旧写法静态扫描（升级检查）
 *
 * 扫描 app/、config/、function/ 下的 PHP 文件，找出在新版框架中已废弃/
 * 已删除的写法并给出修复建议。只做正则匹配，不执行任何代码，零风险。
 *
 * 覆盖的破坏点（对应框架各版本的升级变更）：
 *   - Db::select()->table() 前置链（table() 已改为克隆新链，链必须从表名开始）
 *   - 旧数组路由配置、(:num) 简便占位符、目标 $1 引用
 *   - Request::post() 等静态调用（__callStatic 已删）
 *   - MODULE/CONTROLLER/ACTION 路由常量（define() 已删）
 *   - $this->db() 旧模型辅助、setInc/setDec/getAll/findOrFail 等已删方法
 *   - display($data) 单参数传数组
 *   - page() 参数顺序疑似旧写法（旧: 每页数在前；新: 页码在前）
 */
class UpgradeCheck extends Command
{
    /**
     * @var string
     */
    protected $name = 'upgrade:check';

    /**
     * @var string
     */
    protected $description = '静态扫描 app/config/function 下的旧版写法，输出修复建议';

    /**
     * 扫描规则：[正则, 标题, 修复建议, 是否仅限 route.php]
     *
     * @var array
     */
    private $rules = [
        ["/Db::select\s*\([^)]*\)\s*->\s*table\s*\(/", 'Db::select()->table() 前置链已废弃', '改为 Db::table(表)->select(字段)', false],
        ["/\(:num\)|\(:any\)|\(:alpha\)|\(:alnum\)/", '旧简便占位符 (:num) 已废弃', '改用 :num / :any', true],
        ["/^\s*return\s*\[/m", '旧版数组路由配置已废弃', '改用流式 API：Router::get() / Router::any()', true],
        ["/\\\\?\\\$\\d+/", '路由目标中的 \$1 参数引用已废弃', '匹配参数按序传入目标方法，删除 \$1', true],
        ["/Request::(post|get|isPost|isAjax|header|server|ip|isHttps)\s*\(/", 'Request 静态调用已删除', '控制器内用 \$this->request->xxx()，全局用 Request::current()->xxx()', false],
        ["/\b(ACTION|CONTROLLER|MODULE)\b(?!\s*=)/", '路由常量 ACTION/CONTROLLER/MODULE 已删除', '用 Request::currentRoute() 读取', false],
        ["/\\\$this->db\s*\(/", '旧模型辅助 \$this->db() 已删除', '改用 Db::table()', false],
        ["/->setInc\s*\(|->setDec\s*\(/", 'setInc/setDec 已删除', '改用 ->inc() / ->dec()', false],
        ["/->getAll\s*\(|->findAll\s*\(/", 'getAll/findAll 已删除', '改用 ->get() / ->many()', false],
        ["/->findOrFail\s*\(/", 'findOrFail 已删除', '改用 find(\$id, \'id\', true)', false],
        ["/\$this->failure\s*\(|\$this->view\s*\(/", 'failure()/view() 已删除', '改用 \$this->error() / \$this->display()', false],
        ["/->display\s*\(\s*\\\$data(\[|\b|\))/", 'display() 单参数传数据数组已废弃', '改用两参数形式 display(\$tpl, \$data)', false],
        ["/->page\s*\(\s*\d{2,}\s*[,)]/", 'page() 参数顺序疑似旧写法（旧: 每页数在前）', '新版为 page(页码, 每页数)，请人工确认', false],
        ["/Startmvc\\\\\\\\Lib|namespace App\\\\\\\\/i", '远古框架命名空间（Startmvc\\Lib、App\\...）', '迁移到 app\\home\\controller 等新命名空间', false],
        ["/use\s+pagination\\\\|new\s+\\\\?pagination\\\\/", '旧 pagination 扩展包引用', '改用 startmvc\\core\\Pagination', false],
    ];

    /**
     * @param array $args
     * @return bool 无发现返回 true（退出码 0），有发现返回 false（退出码 1）
     */
    protected function handle(array $args)
    {
        $this->blank();
        $this->info('旧写法扫描（upgrade:check）');
        $this->blank();

        $files = $this->collectFiles();
        if (empty($files)) {
            $this->muted('  没有可扫描的文件（app/、config/、function/ 均为空）');
            return true;
        }

        $total = 0;
        $filesHit = 0;

        foreach ($files as $path) {
            $content = @file_get_contents($path);
            if ($content === false) {
                continue;
            }
            // 剥离注释再匹配：历史遗留的注释性旧写法（升级参考）不应让检查永远红着
            $content = $this->stripComments($content);
            $isRoute = basename($path) === 'route.php';
            $lines = null;
            $hits = [];

            foreach ($this->rules as list($pattern, $title, $fix, $routeOnly)) {
                if ($routeOnly && !$isRoute) {
                    continue;
                }
                if (@preg_match($pattern, '') === false) {
                    continue; // 规则本身写坏时跳过，不让检查工具自己崩掉
                }
                if (!preg_match_all($pattern, $content, $m, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                foreach ($m[0] as $match) {
                    $hits[] = [$this->lineOf($content, $match[1]), $title, trim($match[0]), $fix];
                }
            }

            if (empty($hits)) {
                continue;
            }

            // 同一文件内按行号升序输出，便于对照源码逐条修
            usort($hits, function ($a, $b) {
                return $a[0] <=> $b[0];
            });

            $filesHit++;
            $this->line('  ' . $this->relative($path));
            foreach ($hits as $hit) {
                $total++;
                $this->muted(sprintf('    L%-5d %s', $hit[0], $hit[2]));
                $this->line(sprintf('          %s → %s', $hit[1], $hit[3]));
            }
            $this->blank();
        }

        if ($total === 0) {
            $this->info('扫描完成：' . count($files) . ' 个文件，未发现旧写法');
            $this->blank();
            return true;
        }

        $this->error(sprintf('扫描完成：%d 个文件发现 %d 处旧写法，请按提示修复', $filesHit, $total));
        $this->blank();
        return false;
    }

    /**
     * 收集待扫描文件：app/ 递归 + config/ 与 function/ 一层
     *
     * @return array
     */
    private function collectFiles()
    {
        $files = [];

        $appDir = defined('APP_PATH') ? APP_PATH : $this->rootPath() . 'app';
        foreach (['app' => $appDir, 'config' => $this->rootPath() . 'config', 'function' => $this->rootPath() . 'function'] as $dir) {
            $dir = rtrim(str_replace('\\', '/', $dir), '/');
            if (!is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && strtolower($f->getExtension()) === 'php') {
                    $files[] = str_replace('\\', '/', $f->getPathname());
                }
            }
        }

        sort($files);
        return array_values(array_unique($files));
    }

    /**
     * 按字节偏移计算行号（1 起）
     *
     * @param string $content
     * @param int $offset
     * @return int
     */
    private function lineOf($content, $offset)
    {
        return substr_count($content, "\n", 0, $offset) + 1;
    }

    /**
     * 去掉 PHP 注释（T_COMMENT / T_DOC_COMMENT），其余内容与偏移保持不变
     *
     * 注释字符替换为等量空格（保留换行），保证行号计算不漂移。
     *
     * @param string $content
     * @return string
     */
    private function stripComments($content)
    {
        $tokens = @token_get_all($content);
        if (!is_array($tokens)) {
            return $content; // 语法错误等场景退回原文扫描
        }

        $out = '';
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                // 等长空格替换，保留其中的换行以维持行号
                $out .= preg_replace('/[^\n]/', ' ', $token[1]);
            } else {
                $out .= is_array($token) ? $token[1] : $token;
            }
        }
        return $out;
    }
}
