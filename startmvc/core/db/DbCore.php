<?php

namespace startmvc\core\db;

use Closure;
use PDO;
use PDOException;
use startmvc\core\Exception;
use startmvc\core\Config;
use startmvc\core\Logger;
use startmvc\core\Event;
use startmvc\core\db\DbCache;

/**
 * Dbcore - 实用的查询构建器和PDO类
 *
 * 数据查询的默认返回类型为关联数组(PDO::FETCH_ASSOC)。
 * 如果需要返回对象，可以在查询方法中指定类型为'object'。
 *
 * @package  Pdox
 */
class DbCore implements DbInterface
{
    /**
     * PDOx 版本
     *
     * @var string
     */
    const VERSION = '1.6.0';

    /**
     * @var PDO|null PDO实例
     */
    public $pdo = null;

    /**
     * @var mixed 查询变量
     */
    protected $select = '*';
    protected $from = null;
    protected $where = null;
    protected $limit = null;
    protected $offset = null;
    protected $join = null;
    protected $orderBy = null;
    protected $groupBy = null;
    protected $having = null;
    /**
     * HAVING 条件的绑定值
     *
     * 单独收集而不混进 $bindings：HAVING 在 SQL 文本里位于 WHERE 之后，
     * 若在 having() 调用时直接 push 进 $bindings，遇到 having() 先于 where()
     * 的写法绑定顺序会整体错位（执行时静默查错数据）。
     * 由 buildSelectQuery() 按文本顺序并入。与 $joinBindings 同一思路。
     */
    protected $havingBindings = [];
    protected $grouped = false;
    protected $numRows = 0;
    protected $insertId = null;
    protected $query = null;
    protected $error = null;
    protected $result = [];
    protected $prefix = null;

    /**
     * @var array SQL运算符
     */
    protected $operators = ['=', '!=', '<', '>', '<=', '>=', '<>'];

    /**
     * @var Cache|null 缓存实例
     */
    protected $cache = null;

    /**
     * @var string|null 缓存目录
     */
    protected $cacheDir = null;

    /**
     * @var int 查询总数
     */
    protected $queryCount = 0;

    /**
     * @var bool 调试模式（默认关闭，通过数据库配置 debug 项开启）
     */
    protected $debug = false;

    /**
     * @var int SQL 日志档位：0 关闭 / 1 只记写操作 / 2 全部记录
     */
    protected $logSqlLevel = 2;

    /**
     * @var int SQL 日志保留上限（0 = 不限）
     */
    protected $logSqlMax = 1000;

    /**
     * @var int 事务总数
     */
    protected $transactionCount = 0;

    /**
     * 子节点查询配置
     * @var array
     */
    protected $joinNodes = [];

    /**
     * @var array FROM/JOIN 已声明的表别名集合（别名 => true），
     * 供 join() 原生 ON 条件补表前缀时排除别名引用
     */
    protected $tableAliases = [];

    /**
     * @var array 表名 => 别名（仅显式取了别名的表才记录）。
     * SQL 里表一旦取了别名就只认别名，原生 ON 引用其表名时须替换为别名
     */
    protected $tableAliasOf = [];

    // 存储临时更新数据，用于getSql()方法
    protected $_updateData = [];
    
    // 存储临时插入数据，用于getSql()方法
    protected $_insertData = [];
    
    // 存储最后构建的查询
    protected $_lastQuery = '';
    
    // 存储查询类型
    protected $_queryType = '';

    /**
     * @var array 预处理绑定参数（与SQL中的 ? 占位符按序对应）
     */
    protected $bindings = [];

    /**
     * @var array JOIN ON 值形式的绑定参数（独立于 $bindings 收集）
     * join() 的调用顺序不固定（可能在 where() 之前或之后），而 SQL 文本中
     * JOIN 恒在 WHERE 之前；若混入 $bindings 会按调用序错位。构建时由
     * buildSelectQuery()/buildUpdateQuery() 按 SQL 文本顺序合并进 $bindings。
     */
    protected $joinBindings = [];

    /**
     * @var int joinNode() 前置复制的绑定参数数量（子查询 WHERE 占位符
     * 位于 SELECT 列表，在 SQL 文本中最先出现），供 buildSelectQuery()
     * 把 JOIN 绑定插到子查询绑定之后、主 WHERE 绑定之前
     */
    protected $subqueryBindingsCount = 0;

    /**
     * @var bool 是否允许无WHERE条件的全表更新/删除（危险操作，默认禁止）
     */
    protected $allowFullTable = false;

    /**
     * @var array SQL查询日志
     */
    protected static $sqlLogs = [];

    /**
     * 单例实例集合（按配置内容区分，支持多数据库连接）
     * @var DbCore[]
     */
    protected static $instances = [];

    /**
     * db.changed 广播的重入深度
     *
     * 监听器内部再次写库（例如写审计表）会重新走到 dispatchChanged()，
     * 此时深度已大于 0，直接跳过广播，从而避免无限递归。
     * 一次顶层写入只广播一次，嵌套写入对监听器不可见。
     * @var int
     */
    protected static $eventDepth = 0;

    /**
     * 是否静默数据变更事件（withoutEvents() 作用域内为 true）
     * @var bool
     */
    protected static $eventsDisabled = false;

    /**
     * 是否已连接
     * @var bool
     */
    protected $connected = false;

    /**
     * 表结构字段缓存：[原始表名 => [字段名, ...]]
     *
     * hasColumn() 用。放在实例属性而不是 static：不同连接（库/前缀）各存一份，
     * 克隆体会带走一份快照（只读使用，无碍）；reset() 不清它——这是结构缓存，
     * 不是构建器状态。
     * @var array
     */
    protected $columnsCache = [];

    /**
     * 数据库配置
     * @var array
     */
    protected $config;

    /**
     * 构造函数
     * @param array $config 数据库配置
     */
    public function __construct($config)
    {
        $this->config = $config;
        $this->prefix = $config['prefix'] ?? ''; // 设置表前缀

        // 调试模式从配置读取，默认关闭（生产环境必须保持关闭，否则SQL错误详情会泄露到页面）
        $this->debug = !empty($config['debug']);

        // SQL 日志档位与上限（默认 2 / 1000，与加配置项之前的行为一致）
        $this->logSqlLevel = isset($config['log_sql']) ? (int)$config['log_sql'] : 2;
        $this->logSqlMax = isset($config['log_sql_max']) ? (int)$config['log_sql_max'] : 1000;
        
        // 初始化缓存目录
        if (!empty($config['cachedir'])) {
            $this->cacheDir = $config['cachedir'];
            
            // 确保缓存目录存在
            if (!file_exists($this->cacheDir)) {
                mkdir($this->cacheDir, 0755, true);
            }
        }
        
        // 延迟连接，只在需要时连接
        // $this->connect(); 
    }
    
    /**
     * 获取单例实例（按配置内容区分，不同配置返回不同实例）
     * @param array $config 数据库配置
     * @return DbCore
     */
    public static function getInstance($config = null)
    {
        if ($config === null) {
            $config = \startmvc\core\Config::load('database');
            $config = $config['connections'][$config['driver']];
        }

        // 按配置内容生成唯一键，保证多数据库配置能拿到各自独立的连接实例
        $key = md5(serialize($config));
        if (!isset(static::$instances[$key])) {
            static::$instances[$key] = new static($config);
        }

        return static::$instances[$key];
    }

    /**
     * 连接数据库
     * @return PDO
     * @throws Exception
     */
    protected function connect()
    {
        if ($this->connected) {
            return $this->pdo;
        }

        try {
            $this->pdo = new PDO(
                $this->buildDsn(),
                $this->config['username'] ?? null,
                $this->config['password'] ?? null,
                $this->buildPdoOptions()
            );
            $this->connected = true;
            return $this->pdo;
        } catch (PDOException $e) {
            // PDO异常消息可能携带 host/库名/用户名等敏感信息：
            // 详情写入日志，对外抛出的消息生产环境脱敏
            try {
                (new Logger())->error('数据库连接失败: {msg}', ['msg' => $e->getMessage()]);
            } catch (\Throwable $t) {
                // 日志写入失败不影响异常抛出
            }

            if ($this->debug) {
                throw new \Exception('数据库连接失败：' . $e->getMessage());
            }
            throw new \Exception('数据库连接失败，请检查数据库配置或服务状态');
        }
    }

    /**
     * 按驱动类型构建 DSN
     *
     * @return string
     */
    protected function buildDsn()
    {
        $driver = $this->config['driver'] ?? 'mysql';

        switch ($driver) {
            case 'sqlite':
                // sqlite 只需文件路径，database 配置项即为文件路径
                return 'sqlite:' . $this->config['database'];

            case 'pgsql':
                $dsn = "pgsql:host={$this->config['host']};dbname={$this->config['database']}";
                if (!empty($this->config['port'])) {
                    $dsn .= ";port={$this->config['port']}";
                }
                return $dsn;

            case 'oracle':
            case 'oci':
                return "oci:dbname={$this->config['host']}/{$this->config['database']}"
                    . (!empty($this->config['charset']) ? ";charset={$this->config['charset']}" : '');

            case 'mysql':
            default:
                $dsn = "mysql:host={$this->config['host']};dbname={$this->config['database']}";
                if (!empty($this->config['port'])) {
                    $dsn .= ";port={$this->config['port']}";
                }
                if (!empty($this->config['charset'])) {
                    $dsn .= ";charset={$this->config['charset']}";
                }
                return $dsn;
        }
    }

    /**
     * 构建 PDO 连接选项
     *
     * 框架安全默认值 + 配置 options 合并（配置优先），
     * 可用于传入 SSL 证书等选项，例如 MySQL：
     * 'options' => [PDO::MYSQL_ATTR_SSL_CA => '/path/ca.pem', PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true]
     *
     * @return array
     */
    protected function buildPdoOptions()
    {
        $defaults = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false, // 原生预处理（安全基线，不建议覆盖）
        ];

        $options = $this->config['options'] ?? [];
        if (!is_array($options)) {
            throw new \InvalidArgumentException('数据库配置 options 必须是数组');
        }

        // 并集运算：用户配置的键优先，未配置的用框架默认值
        return $options + $defaults;
    }

    /**
     * 底层 PDO 实例（首次调用会建立连接）
     */
    public function getPdo()
    {
        return $this->connect();
    }

    /**
     * 设置查询的表名
     * 
     * @param $table 表名
     *
     * @return $this
     */
    public function table($table)
    {
        // 每次返回全新的构建器：克隆单例（共享同一 PDO 句柄，事务语义不变）后
        // 状态归零，链与链之间彻底隔离。此前的共享单例方案下，构建后、执行前
        // 穿插执行其他查询（SHOW COLUMNS、聚合、原生 query 等），执行链的
        // reset() 会把未执行链的 from/where/bindings 一并清掉 —— 轻则 get()
        // 报"未指定查询表名"，重则残留绑定污染穿插的查询（HY093）。
        //
        // 注意：链必须从 Db::table() / Db::from() 开始；select()/where() 等在
        // table() 之前调用的前置写法已废弃，其状态不带入新链（单例一并清零）。
        $query = clone $this;
        $query->reset();
        $this->reset();

        $tables = is_array($table) ? $table : explode(',', $table);

        // FROM 重新定义，别名映射随之重建（join() 之后才设置的别名无效属预期：
        // ON 条件在 join() 调用时已即时完成前缀替换）
        $query->tableAliases = [];
        $query->tableAliasOf = [];

        $parts = [];
        foreach ($tables as $t) {
            // 记录别名（供原生 ON 条件补前缀时判断），再逐个校验表名（支持别名），防止表名注入
            $query->collectTableAlias($t);
            $parts[] = $query->parseTable($t);
        }
        $query->from = implode(', ', $parts);

        return $query;
    }

    /**
     * table() 的别名
     */
    public function from($table)
    {
        return $this->table($table);
    }

    /**
     * 设置SELECT查询的字段
     * 
     * @param array|string $fields 要查询的字段
     *
     * @return $this
     */
    public function select($fields)
    {
        $select = is_array($fields) ? implode(', ', $fields) : $fields;
        $this->optimizeSelect($select);

        return $this;
    }

    /**
     * 字段最大值
     */
    public function max($field)
    {
        return $this->executeAggregate('MAX', $field);
    }

    /**
     * 字段最小值
     */
    public function min($field)
    {
        return $this->executeAggregate('MIN', $field);
    }

    /**
     * 获取字段的总和
     * 
     * @param string $field 字段名
     * @return int|float|string|null 字段的总和或SQL字符串
     */
    public function sum($field)
    {
        $result = $this->executeAggregate('SUM', $field);
        
        // 如果返回的是SQL字符串，直接返回
        if (is_string($result)) {
            return $result;
        }
        
        return $result !== null ? (is_numeric($result) ? +$result : $result) : null;
    }

    /**
     * 获取记录数量
     * 
     * @param string $field 字段名，默认为 '*'
     * @return int|string 记录数量或SQL字符串
     */
    public function count($field = '*')
    {
        $result = $this->executeAggregate('COUNT', $field);
        
        // 如果返回的是SQL字符串，直接返回
        if (is_string($result)) {
            return $result;
        }
        
        return $result !== null ? (int)$result : 0;
    }

    /**
     * 获取字段的平均值
     * 
     * @param string $field 字段名
     * @return float|string|null 字段的平均值或SQL字符串
     */
    public function avg($field)
    {
        $result = $this->executeAggregate('AVG', $field);
        
        // 如果返回的是SQL字符串，直接返回
        if (is_string($result)) {
            return $result;
        }
        
        return $result !== null ? (float)$result : null;
    }

    /**
     * 克隆查询构建器（用于聚合查询等场景）
     * 
     * @return void
     */
    public function __clone()
    {
        // PDO 对象不能被克隆，需要保持引用
        // 其他属性会自动被克隆
    }

    /**
     * 构建聚合查询的 SQL（COUNT/MAX/MIN/SUM/AVG 共用）
     *
     * 聚合查询不需要 select、limit、offset、orderBy，这里统一清掉。
     * 此前「只取 SQL」的分支漏清 limit，导致 getSql()->count() 显示的语句带
     * LIMIT 而真实执行不带，快照与执行对不上。
     *
     * @param string $function 聚合函数名（MAX、MIN、SUM、COUNT、AVG）
     * @param string $field 字段名
     * @return string 带占位符的 SQL
     */
    protected function buildAggregateQuery($function, $field)
    {
        // 字段名校验（允许 COUNT(*) 的 *），防止聚合字段注入
        if (trim((string)$field) !== '*') {
            $field = $this->validateIdentifier($field);
        }

        $clone = clone $this;
        $clone->select = $function . '(' . $field . ') as aggregate_value';
        $clone->limit = null;
        $clone->offset = null;
        $clone->orderBy = null;

        return $clone->buildSelectQuery();
    }

    /**
     * 执行聚合查询的通用方法
     * 
     * @param string $function 聚合函数名（MAX、MIN、SUM、COUNT、AVG）
     * @param string $field 字段名
     * @return mixed 聚合结果
     */
    protected function executeAggregate($function, $field)
    {
        $result = null;

        // 构建与执行全程放进 try：聚合跑在克隆体上，query() 的 finally 只清克隆体，
        // 原构建器的清理必须由这里负责。失败路径（列名非法、类型转换失败等）原先
        // 走不到函数尾部的 reset()，from/where/bindings 会留在共享实例上，让后续
        // 查询带着上一条的 WHERE —— 与「SQL 失败后条件泄漏」是同一类缺陷。
        try {
            $query = $this->buildAggregateQuery($function, $field);

            // 在克隆体上执行，避免 query() 内部的 reset() 影响原构建器
            $clone = clone $this;
            $result = $clone->query($query, false);
        } finally {
            // 聚合在克隆体上执行，原构建器需同步重置并清空缓存标记，
            // 防止WHERE条件与绑定参数泄漏到同连接的下一次查询（如paginate的计数与数据查询）
            $this->reset();
            $this->cache = null;
        }
        
        // 返回聚合结果
        if ($result && is_array($result) && isset($result['aggregate_value'])) {
            return $result['aggregate_value'];
        }
        
        return null;
    }

    /**
     * 表连接操作
     * 
     * @param string      $table 要连接的表名
     * @param string|null $field1 第一个字段
     * @param string|null $operator 操作符
     * @param string|null $field2 第二个字段
     * @param string      $type 连接类型
     *
     * @return $this
     */
    public function join($table, $field1 = null, $operator = null, $field2 = null, $type = '')
    {
        // JOIN类型白名单，防止拼接注入
        $type = strtoupper(trim((string)$type));
        $allowedTypes = ['', 'INNER', 'LEFT', 'RIGHT', 'FULL OUTER', 'LEFT OUTER', 'RIGHT OUTER', 'CROSS'];
        if (!in_array($type, $allowedTypes, true)) {
            throw new \InvalidArgumentException('非法的JOIN类型: ' . $type);
        }
        $type = $type === '' ? '' : $type . ' ';

        // 记录本表别名（供原生 ON 条件补表前缀时判断）
        $this->collectTableAlias($table);

        // 表名校验（支持别名）
        $table = $this->parseTable($table);

        $on = $field1;
        if (!is_null($operator)) {
            $isValueForm = !in_array($operator, $this->operators);
            $on = $isValueForm
                // 两参形式时 $operator 是值，走占位符绑定（与 where 等构建方法一致，
                // 从机制上杜绝注入，不再依赖 PDO::quote 与连接字符集）；
                // 绑定进 $joinBindings 而非 $bindings，避免与 WHERE 绑定按调用序错位
                ? $this->validateIdentifier($field1, true) . ' = ' . $this->bindJoinValue($operator) . (!is_null($field2) ? ' ' . $field2 : '')
                : $this->validateIdentifier($field1, true) . ' ' . $operator . ' ' . $this->validateIdentifier($field2, true);
        }

        // ON 条件里的表名统一补前缀（别名/已带前缀/库名限定除外），
        // 修掉原生 ON 写法表名裸奔导致查询失败的问题
        $on = $this->applyTablePrefix($on);

        $this->join = (is_null($this->join))
            ? ' ' . $type . 'JOIN' . ' ' . $table . ' ON ' . $on
            : $this->join . ' ' . $type . 'JOIN' . ' ' . $table . ' ON ' . $on;

        return $this;
    }

    /**
     * INNER JOIN 连接（join() 的变体）
     */
    public function innerJoin($table, $field1, $operator = null, $field2 = null)
    {
        return $this->join($table, $field1, $operator, $field2, 'INNER ');
    }

    /**
     * LEFT JOIN 连接（join() 的变体）
     */
    public function leftJoin($table, $field1, $operator = null, $field2 = null)
    {
        return $this->join($table, $field1, $operator, $field2, 'LEFT ');
    }

    /**
     * RIGHT JOIN 连接（join() 的变体）
     */
    public function rightJoin($table, $field1, $operator = null, $field2 = null)
    {
        return $this->join($table, $field1, $operator, $field2, 'RIGHT ');
    }

    /**
     * FULL OUTER JOIN 连接（join() 的变体）
     */
    public function fullOuterJoin($table, $field1, $operator = null, $field2 = null)
    {
        return $this->join($table, $field1, $operator, $field2, 'FULL OUTER ');
    }

    /**
     * LEFT OUTER JOIN 连接（join() 的变体）
     */
    public function leftOuterJoin($table, $field1, $operator = null, $field2 = null)
    {
        return $this->join($table, $field1, $operator, $field2, 'LEFT OUTER ');
    }

    /**
     * RIGHT OUTER JOIN 连接（join() 的变体）
     */
    public function rightOuterJoin($table, $field1, $operator = null, $field2 = null)
    {
        return $this->join($table, $field1, $operator, $field2, 'RIGHT OUTER ');
    }

    /**
     * WHERE条件查询 - 支持多种灵活写法
     * 
     * 支持的用法：
     * where('id', 1)                           // id = 1（值自动绑定）
     * where('id', '>', 1)                      // id > 1
     * where('id', 'in', [1,2,3])              // id IN (1,2,3)
     * where('name', 'like', '%admin%')         // name LIKE '%admin%'
     * where('id', 'between', [1,10])          // id BETWEEN 1 AND 10
     * where('user|email', 'admin')             // user='admin' OR email='admin'
     * where('id&status', 1)                    // id=1 AND status=1
     * where('tag_ids', 'find_in_set', 6)      // FIND_IN_SET(6, tag_ids)
     * where('id=? AND status=?', [1, 1])      // 参数绑定
     * where(['id' => 1, 'status' => 1])       // 数组条件
     * where([['id', '>', 1], ['name', 'like', '%admin%']]) // 复杂数组
     * where('id=1 AND status=2')              // 原生条件直通（信任入口，禁止传用户输入，推荐用 whereRaw()）
     * where('active')                         // 真值条件 WHERE active（单字段名）
     *
     * 注意: 判断字段为 NULL 请用 where('field', 'IS NULL') 或 whereNull()
     *
     * @param array|string $where 条件
     * @param string|array $operator 操作符或值
     * @param mixed $val 值
     * @param string $logic 逻辑连接符 AND/OR
     * @param bool $not 是否对条件取反（NOT (...)）
     *
     * @return $this
     */
    public function where($where, $operator = null, $val = null, $logic = 'AND', $not = false)
    {
        if (is_null($where) || (is_string($where) && empty($where))) {
            return $this;
        }

        // 逻辑连接符白名单，防止拼接注入
        $logic = strtoupper(trim((string)$logic)) === 'OR' ? 'OR' : 'AND';

        $condition = $this->parseWhereCondition($where, $operator, $val, $logic);

        if ($not) {
            $condition = 'NOT (' . $condition . ')';
        }

        return $this->appendWhere($condition, $logic);
    }

    /**
     * 解析WHERE条件
     * 
     * @param mixed $where 条件
     * @param mixed $operator 操作符
     * @param mixed $val 值
     * @param string $logic 逻辑连接符
     * @return string 解析后的条件
     */
    protected function parseWhereCondition($where, $operator, $val, $logic)
    {
        // 1. 数组条件处理
        if (is_array($where)) {
            return $this->parseArrayWhere($where, $logic);
        }

        // 2. 参数绑定 where('id=? AND status=?', [1, 1])
        if (is_array($operator)) {
            return $this->parseBindWhere($where, $operator);
        }

        // 3. 特殊字段语法 user|email 或 id&status
        if (strpos($where, '|') !== false || strpos($where, '&') !== false) {
            return $this->parseSpecialFieldWhere($where, $operator);
        }

        // 4. 标准条件处理
        return $this->parseStandardWhere($where, $operator, $val);
    }

    /**
     * 解析数组WHERE条件
     * 
     * @param array $conditions 条件数组
     * @param string $logic 逻辑连接符
     * @return string
     */
    protected function parseArrayWhere($conditions, $logic)
    {
        $whereParts = [];
        
        foreach ($conditions as $key => $condition) {
            if (is_numeric($key)) {
                // 索引数组: [['id', '>', 1], ['name', 'like', '%admin%']]
                if (is_array($condition)) {
                    $field = $condition[0] ?? '';
                    $op = $condition[1] ?? '=';
                    $value = $condition[2] ?? '';
                    $subLogic = $condition[3] ?? 'AND';
                    
                    $whereParts[] = $this->parseStandardWhere($field, $op, $value);
                }
            } else {
                // 关联数组: ['id' => 1, 'status' => 1]
                $whereParts[] = $this->validateIdentifier($key, true) . ' = ' . $this->bind($condition);
            }
        }
        
        return implode(' ' . $logic . ' ', $whereParts);
    }

    /**
     * 解析参数绑定WHERE条件
     *
     * 真预处理下模板原样保留（含 ? 占位符），参数直接收集绑定，
     * 不再做字符串拆分替换——彻底避免模板字面量含 ? 导致参数错位的问题。
     *
     * @param string $where SQL模板
     * @param array $params 参数数组
     * @return string
     */
    protected function parseBindWhere($where, $params)
    {
        $this->mergeBindings(array_values($params));
        return $where;
    }

    /**
     * 解析特殊字段WHERE条件 (user|email 或 id&status)
     * 
     * @param string $where 字段表达式
     * @param mixed $operator 值
     * @return string
     */
    protected function parseSpecialFieldWhere($where, $operator)
    {
        if (strpos($where, '|') !== false) {
            // OR条件: user|email
            $fields = explode('|', $where);
            $conditions = [];
            foreach ($fields as $field) {
                $conditions[] = $this->validateIdentifier(trim($field), true) . ' = ' . $this->bind($operator);
            }
            return '(' . implode(' OR ', $conditions) . ')';
        }

        if (strpos($where, '&') !== false) {
            // AND条件: id&status
            $fields = explode('&', $where);
            $conditions = [];
            foreach ($fields as $field) {
                $conditions[] = $this->validateIdentifier(trim($field), true) . ' = ' . $this->bind($operator);
            }
            return '(' . implode(' AND ', $conditions) . ')';
        }

        return $this->validateIdentifier($where, true) . ' = ' . $this->bind($operator);
    }

    /**
     * 解析标准WHERE条件
     * 
     * @param string $field 字段名
     * @param string $operator 操作符
     * @param mixed $val 值
     * @return string
     */
    protected function parseStandardWhere($field, $operator, $val)
    {
        // 单参数调用（无操作符与值）
        if (is_null($operator) && is_null($val)) {
            // 原生SQL条件直通（收紧后的单词边界检测）：
            // 此为信任入口，严禁传入用户输入，推荐显式使用 whereRaw() 表明意图
            if ($this->isRawSqlCondition($field)) {
                return $field;
            }
            // 单个字段名：视为真值条件 WHERE field（经标识符校验，安全）；
            // 同时修复旧版把含 in/like 子串的字段名（如 login）误判为原生SQL的问题
            return $this->validateIdentifier($field, true);
        }

        // 字段名校验，防止标识符注入
        $field = $this->validateIdentifier($field, true);

        // 如果只有两个参数，第二个参数通常是值；
        // 但 IS NULL / IS NOT NULL 等特殊运算符例外（修复 where('col','IS NULL') 误作等值判断的问题）
        if (is_null($val)) {
            $specialOps = ['is null', 'isnull', 'is not null', 'isnotnull'];
            if (is_string($operator) && in_array(strtolower(trim($operator)), $specialOps, true)) {
                $operator = strtolower(trim($operator));
            } else {
                $val = $operator;
                $operator = '=';
            }
        }

        $operator = strtolower($operator);

        switch ($operator) {
            case 'in':
            case 'not in':
                return $this->buildInCondition($field, $val, $operator);
                
            case 'between':
            case 'not between':
                return $this->buildBetweenCondition($field, $val, $operator);
                
            case 'like':
            case 'not like':
                return $field . ' ' . strtoupper($operator) . ' ' . $this->bind($val);

            case 'find_in_set':
                return 'FIND_IN_SET(' . $this->bind($val) . ', ' . $field . ')';

            case 'is null':
            case 'isnull':
                return $field . ' IS NULL';

            case 'is not null':
            case 'isnotnull':
                return $field . ' IS NOT NULL';

            case 'regexp':
            case 'not regexp':
            case 'rlike':
                return $field . ' ' . strtoupper($operator) . ' ' . $this->bind($val);

            default:
                // 标准操作符: =, >, <, >=, <=, <>, !=
                if (in_array($operator, ['=', '>', '<', '>=', '<=', '<>', '!='], true)) {
                    return $field . ' ' . $operator . ' ' . $this->bind($val);
                }
                // 未知操作符直接抛错，fail-fast：
                // 原逻辑会把操作符当值、静默丢弃$val（如 where('name','regexp','^a') 变成 name='regexp'），
                // 条件悄悄变宽属于安全隐患，必须显式报错
                throw new \InvalidArgumentException('不支持的WHERE操作符: ' . $operator);
        }
    }

    /**
     * 构建IN条件
     *
     * @param string $field 字段名
     * @param mixed $val 值
     * @param string $operator 操作符
     * @return string
     */
    protected function buildInCondition($field, $val, $operator)
    {
        if (is_string($val)) {
            $val = explode(',', $val);
        }

        if (!is_array($val)) {
            $val = [$val];
        }

        $placeholders = [];
        foreach ($val as $v) {
            $placeholders[] = $this->bind($v);
        }
        return $field . ' ' . strtoupper($operator) . ' (' . implode(', ', $placeholders) . ')';
    }

    /**
     * 构建BETWEEN条件
     * 
     * @param string $field 字段名
     * @param mixed $val 值
     * @param string $operator 操作符
     * @return string
     */
    protected function buildBetweenCondition($field, $val, $operator)
    {
        if (is_string($val)) {
            $val = explode(',', $val);
        }
        
        if (!is_array($val) || count($val) < 2) {
            throw new \InvalidArgumentException('BETWEEN条件需要两个值');
        }
        
        return $field . ' ' . strtoupper($operator) . ' ' .
               $this->bind($val[0]) . ' AND ' . $this->bind($val[1]);
    }

    /**
     * 检查是否是原生SQL条件（收紧版：单词边界匹配）
     *
     * 旧版用子串匹配，字段名含 in/like 子串会被误判
     * （如 login 含 "IN"、singer 含 "IN"、likewise 含 "LIKE"）。
     *
     * @param string $condition 条件字符串
     * @return bool
     */
    protected function isRawSqlCondition($condition)
    {
        $condition = trim((string)$condition);
        if ($condition === '') {
            return false;
        }

        // 比较操作符: = > < >= <= <> !=
        if (preg_match('/[=<>]|!=/', $condition)) {
            return true;
        }

        // SQL关键字必须以完整单词出现（\b 单词边界，避免 login/singer 之类误判）
        if (preg_match('/\b(LIKE|IN|BETWEEN|IS\s+NULL|IS\s+NOT\s+NULL|REGEXP|RLIKE|AND|OR|NOT|EXISTS)\b/i', $condition)) {
            return true;
        }

        return false;
    }

    /**
     * 原生WHERE条件（显式信任入口）
     *
     * 直接拼接SQL片段，不做转义与校验，适用于复杂表达式、子查询、函数调用等场景。
     * 安全警告：严禁传入用户输入！用户数据请使用 where()/where('field=?', [$v]) 绑定。
     *
     * 用法: whereRaw('FIND_IN_SET(?, tag_ids)', ... ) 不支持占位符，
     *       需要绑定时请用 where('FIND_IN_SET(?, tag_ids)', [6]) 模板模式
     *
     * @param string $condition 原生SQL条件片段
     * @param string $logic 逻辑连接符 AND/OR
     * @return $this
     */
    public function whereRaw($condition, $logic = 'AND')
    {
        $condition = trim((string)$condition);
        if ($condition === '') {
            return $this;
        }

        return $this->appendWhere($condition, $logic);
    }

    /**
     * OR 连接的原生 WHERE 条件（whereRaw() 的 OR 版本）
     */
    public function orWhereRaw($condition)
    {
        return $this->whereRaw($condition, 'OR');
    }

    /**
     * OR WHERE 条件（where() 的 OR 版本）
     */
    public function orWhere($where, $operator = null, $val = null)
    {
        return $this->where($where, $operator, $val, 'OR');
    }

    /**
     * NOT WHERE 条件（where() 取反后整段加 NOT）
     */
    public function notWhere($where, $operator = null, $val = null)
    {
        return $this->where($where, $operator, $val, 'AND', true);
    }

    /**
     * OR NOT WHERE 条件（where() 取反后整段加 NOT，用 OR 连接）
     */
    public function orNotWhere($where, $operator = null, $val = null)
    {
        return $this->where($where, $operator, $val, 'OR', true);
    }

    /**
     * 判断字段为NULL（支持数组批量）
     *
     * 支持单字段与字段数组两种形式；数组形式逐字段生成条件，用 AND 连接。
     * 例：whereNull('deleted_at') / whereNull(['a', 'b'])
     *
     * @param string|array $where 字段名或字段名数组
     * @param bool         $not   是否取 NOT NULL
     *
     * @return $this
     */
    public function whereNull($where, $not = false)
    {
        // 数组形式：逐字段生成条件后整体交给 appendWhere（保持 grouped 语义一致）
        if (is_array($where)) {
            foreach ($where as $column) {
                $this->whereNull($column, $not);
            }
            return $this;
        }

        // 注意：' IS ' 与 NULL 之间不留空格——NOT 分支由 NOT 自带尾部空格，避免 "IS  NOT NULL" 双空格
        $condition = $this->validateIdentifier($where, true)
            . ' IS ' . ($not ? 'NOT ' : '') . 'NULL';

        return $this->appendWhere($condition, 'AND');
    }

    /**
     * 非 NULL 判断（whereNull() 的取反，支持数组）
     */
    public function whereNotNull($where)
    {
        return $this->whereNull($where, true);
    }

    /**
     * 追加一个 WHERE 条件片段（所有条件方法的统一出口）
     *
     * 集中处理两件容易各写各的、从而出错的事：
     *   ① grouped() 语义：若当前处于 grouped() 内，本条件需以 '(' 开头，
     *      由 grouped() 结尾统一补 ')'；并复位 $grouped 标记（只对第一条条件生效）。
     *   ② AND/OR 连接：拼接时统一加一个空格。
     *
     * 历史上 where()/whereRaw()/in()/findInSet()/between()/like() 各自复制了这段逻辑，
     * 而 whereNull()/whereNotNull() 漏了 ① —— 导致 grouped() 内使用 whereNull() 时
     * 生成的 SQL 左括号不闭合（如 "deleted_at IS NULL)"），属语法错误。
     * 现统一走本方法，杜绝同类遗漏。
     *
     * @param string $condition 已构建好的条件片段（不含括号与连接词）
     * @param string $andOr     连接词 AND/OR
     *
     * @return $this
     */
    protected function appendWhere($condition, $andOr = 'AND')
    {
        if ($this->grouped) {
            $condition = '(' . $condition;
            $this->grouped = false;
        }

        $andOr = strtoupper(trim((string)$andOr)) === 'OR' ? 'OR' : 'AND';

        $this->where = is_null($this->where)
            ? $condition
            : $this->where . ' ' . $andOr . ' ' . $condition;

        return $this;
    }

    /**
     * @param Closure $obj
     *
     * @return $this
     */
    public function grouped(Closure $obj)
    {
        $this->grouped = true;
        call_user_func_array($obj, [$this]);
        $this->where .= ')';

        return $this;
    }

    /**
     * IN条件查询
     * 
     * @param string $field 字段名
     * @param array  $keys 值数组
     * @param string $type 类型
     * @param string $andOr 连接词（AND/OR）
     *
     * @return $this
     */
    public function in($field, array $keys, $type = '', $andOr = 'AND')
    {
        if (is_array($keys)) {
            $_keys = [];
            foreach ($keys as $k => $v) {
                $_keys[] = $this->bind($v);
            }
            $where = $this->validateIdentifier($field, true) . ' ' . $type . 'IN (' . implode(', ', $_keys) . ')';

            $this->appendWhere($where, $andOr);
        }

        return $this;
    }

    /**
     * NOT IN 条件（in() 的取反）
     */
    public function notIn($field, array $keys)
    {
        return $this->in($field, $keys, 'NOT ', 'AND');
    }

    /**
     * OR IN 条件（in() 的 OR 版本）
     */
    public function orIn($field, array $keys)
    {
        return $this->in($field, $keys, '', 'OR');
    }

    /**
     * OR NOT IN 条件（in() 的取反 + OR 连接）
     */
    public function orNotIn($field, array $keys)
    {
        return $this->in($field, $keys, 'NOT ', 'OR');
    }

    /**
     * FIND_IN_SET条件查询
     * 
     * @param string         $field 字段名
     * @param string|integer $key 查找的值
     * @param string         $type 类型
     * @param string         $andOr 连接词（AND/OR）
     *
     * @return $this
     */
    public function findInSet($field, $key, $type = '', $andOr = 'AND')
    {
        $where =  $type . 'FIND_IN_SET (' . $this->bind($key) . ', ' . $this->validateIdentifier($field, true) . ')';

        return $this->appendWhere($where, $andOr);
    }

    /**
     * NOT FIND_IN_SET 条件（findInSet() 的取反）
     */
    public function notFindInSet($field, $key)
    {
        return $this->findInSet($field, $key, 'NOT ');
    }

    /**
     * OR FIND_IN_SET 条件（findInSet() 的 OR 版本）
     */
    public function orFindInSet($field, $key)
    {
        return $this->findInSet($field, $key, '', 'OR');
    }

    /**
     * OR NOT FIND_IN_SET 条件（findInSet() 的取反 + OR 连接）
     */
    public function orNotFindInSet($field, $key)
    {
        return $this->findInSet($field, $key, 'NOT ', 'OR');
    }

    /**
     * BETWEEN条件查询
     * 
     * @param string     $field 字段名
     * @param string|int $value1 最小值
     * @param string|int $value2 最大值
     * @param string     $type 类型
     * @param string     $andOr 连接词（AND/OR）
     *
     * @return $this
     */
    public function between($field, $value1, $value2, $type = '', $andOr = 'AND')
    {
        $where = '(' . $this->validateIdentifier($field, true) . ' ' . $type . 'BETWEEN ' . ($this->bind($value1) . ' AND ' . $this->bind($value2)) . ')';

        return $this->appendWhere($where, $andOr);
    }

    /**
     * NOT BETWEEN 条件（between() 的取反）
     */
    public function notBetween($field, $value1, $value2)
    {
        return $this->between($field, $value1, $value2, 'NOT ', 'AND');
    }

    /**
     * OR BETWEEN 条件（between() 的 OR 版本）
     */
    public function orBetween($field, $value1, $value2)
    {
        return $this->between($field, $value1, $value2, '', 'OR');
    }

    /**
     * OR NOT BETWEEN 条件（between() 的取反 + OR 连接）
     */
    public function orNotBetween($field, $value1, $value2)
    {
        return $this->between($field, $value1, $value2, 'NOT ', 'OR');
    }

    /**
     * LIKE条件查询
     * 
     * @param string $field 字段名
     * @param string $data 匹配的数据
     * @param string $type 类型
     * @param string $andOr 连接词（AND/OR）
     *
     * @return $this
     */
    public function like($field, $data, $type = '', $andOr = 'AND')
    {
        $where = $this->validateIdentifier($field, true) . ' ' . $type . 'LIKE ' . $this->bind($data);

        return $this->appendWhere($where, $andOr);
    }

    /**
     * OR LIKE 条件（like() 的 OR 版本）
     */
    public function orLike($field, $data)
    {
        return $this->like($field, $data, '', 'OR');
    }

    /**
     * NOT LIKE 条件（like() 的取反）
     */
    public function notLike($field, $data)
    {
        return $this->like($field, $data, 'NOT ', 'AND');
    }

    /**
     * OR NOT LIKE 条件（like() 的取反 + OR 连接）
     */
    public function orNotLike($field, $data)
    {
        return $this->like($field, $data, 'NOT ', 'OR');
    }

    /**
     * 设置查询结果的行数
     *
     * 只接受「行数」一个参数。分页请用 page($page, $perPage)，
     * 或链式 ->limit($rows)->offset($offset)。
     *
     * @param int $rows 返回的最大行数
     *
     * @return $this
     * @throws \InvalidArgumentException 传入第二个参数时
     */
    public function limit($rows)
    {
        // 老版本的 limit($a, $b) 生成 "LIMIT $a, $b"（MySQL 的「偏移, 行数」顺序），
        // 和常见 ORM 的「行数, 偏移」正好相反，极易写反且第一页静默返回空集。
        // PHP 对用户函数的多余实参不报错，这里必须主动拦下，否则会静默退化成单参。
        if (func_num_args() > 1) {
            throw new \InvalidArgumentException(
                'limit() 只接受行数。分页请用 page($page, $perPage)，或 ->limit($rows)->offset($offset)'
            );
        }

        // 强制整型，防止LIMIT子句注入（LIMIT无法使用占位符绑定）
        $this->limit = max(0, (int)$rows);

        return $this;
    }

    /**
     * 设置查询结果的OFFSET
     * 
     * @param int $offset 偏移量
     *
     * @return $this
     */
    public function offset($offset)
    {
        $this->offset = max(0, (int)$offset);

        return $this;
    }

    /**
     * 设置分页
     *
     * @param int $page 页码（从 1 开始）
     * @param int $perPage 每页记录数
     *
     * @return $this
     */
    public function page($page, $perPage)
    {
        // 强制整型并保证下限，防止LIMIT注入与非法分页参数
        $page = max(1, (int)$page);
        $perPage = max(1, (int)$perPage);

        $this->limit = $perPage;
        $this->offset = ($page - 1) * $perPage;

        return $this;
    }

    /**
     * 追加分组
     *
     * 语义是「追加」不是「覆盖」，与 order() 保持一致：多次调用按顺序拼成多字段 GROUP BY。
     * 要丢掉已有分组用 regroup()：regroup() 无参 = 清空，regroup($columns) = 清空后重设。
     *
     * @param string|array $groupBy 分组字段
     *
     * @return $this
     */
    public function group($groupBy)
    {
        $items = is_array($groupBy) ? $groupBy : explode(',', $groupBy);
        $items = array_map(function ($item) {
            return $this->validateIdentifier(trim($item), true);
        }, $items);

        $this->appendGroup(implode(', ', $items));
        return $this;
    }

    /**
     * group() 的别名。保留此名称以贴合 SQL 习惯
     */
    public function groupBy($groupBy)
    {
        return $this->group($groupBy);
    }

    /**
     * 覆盖分组 / 清空分组
     *
     * 与 group() 的区别是「先清空已有分组」，两种用法：
     *   - regroup()          不传字段：把分组整个清掉（SQL 里不再有 GROUP BY）；
     *   - regroup($columns)  传字段：清掉旧分组后按新字段重新分组。
     *
     * @param string|array|null $groupBy 分组字段；null 表示只清空
     *
     * @return $this
     */
    public function regroup($groupBy = null)
    {
        $this->groupBy = null;

        // 无字段：仅清空，不再叠加任何分组
        if ($groupBy === null) {
            return $this;
        }

        return $this->group($groupBy);
    }

    /**
     * 把一段分组列追加到当前分组后面（内部用，保证 group()/regroup() 拼接口径一致）
     *
     * @param string $sql 已校验过的分组列片段
     * @return void
     */
    protected function appendGroup($sql)
    {
        if ($sql === '') {
            throw new \InvalidArgumentException('非法的分组字段: 空的分组段');
        }

        $this->groupBy = ($this->groupBy === null || $this->groupBy === '')
            ? $sql
            : $this->groupBy . ', ' . $sql;
    }

    /**
     * 追加 HAVING 条件（AND 连接）
     *
     * 语义是「追加」不是「覆盖」，与 order()/group() 一致：多次调用按顺序用 AND 拼成多条件。
     * 需要 OR 用 orHaving()，需要丢掉已有条件用 rehaving()。
     *
     * 三种写法：
     *   - having('cnt', '>', 5)      三参：字段 + 操作符 + 值
     *   - having('cnt', 5)           两参：视为 cnt > 5
     *   - having('cnt > ?', [5])     模板：第一参是含 ? 的 SQL 片段，第二参是绑定数组
     *
     * @param string            $field 字段名（或含 ? 占位的模板片段）
     * @param string|array|null $operator 操作符，或模板模式的绑定数组
     * @param string|null       $val 值
     *
     * @return $this
     */
    public function having($field, $operator = null, $val = null)
    {
        return $this->appendHaving($field, $operator, $val, 'AND');
    }

    /**
     * 追加 HAVING 条件（OR 连接）
     *
     * 参数写法同 having()，只把连接词换成 OR。
     *
     * @param string            $field 字段名（或含 ? 占位的模板片段）
     * @param string|array|null $operator 操作符，或模板模式的绑定数组
     * @param string|null       $val 值
     *
     * @return $this
     */
    public function orHaving($field, $operator = null, $val = null)
    {
        return $this->appendHaving($field, $operator, $val, 'OR');
    }

    /**
     * 覆盖 HAVING 条件 / 清空 HAVING 条件
     *
     * 与 having() 的区别是「先清空已有条件与绑定」，两种用法：
     *   - rehaving()                     不传参数：把 HAVING 整个清掉（SQL 里不再有 HAVING）；
     *   - rehaving($field, $op, $val)    传参数：清掉旧条件后按新条件重新设置。
     *
     * 清空必须连 $havingBindings 一起清：只清 SQL 不清绑定会留下孤儿参数，
     * 执行时报「参数数量不匹配」。
     *
     * @param string|array|null $field 字段名（或含 ? 占位的模板片段）；null 表示只清空
     * @param string|array|null $operator 操作符，或模板模式的绑定数组
     * @param string|null       $val 值
     *
     * @return $this
     */
    public function rehaving($field = null, $operator = null, $val = null)
    {
        $this->having = null;
        $this->havingBindings = [];

        // 无参数：仅清空，不再叠加任何条件
        if ($field === null) {
            return $this;
        }

        return $this->having($field, $operator, $val);
    }

    /**
     * 组装一段 HAVING 条件并追加到已有条件后面（having()/orHaving() 共用）
     *
     * @param string            $field 字段名（或模板片段）
     * @param string|array|null $operator 操作符，或模板模式的绑定数组
     * @param string|null       $val 值
     * @param string            $boolean 与已有条件的连接词（AND / OR）
     * @return $this
     */
    protected function appendHaving($field, $operator, $val, $boolean)
    {
        if (is_array($operator)) {
            // 模板绑定模式: $field 为含 ? 占位的模板，参数进 havingBindings（真预处理，不再拆分替换）
            foreach (array_values($operator) as $value) {
                $this->bindHavingValue($value);
            }
            $sql = (string)$field;
        } elseif (!in_array($operator, $this->operators)) {
            // 两参模式: having('count', 5) 视为 count > 5
            $sql = $this->validateIdentifier($field, true) . ' > ' . $this->bindHavingValue($operator);
        } else {
            $sql = $this->validateIdentifier($field, true) . ' ' . $operator . ' ' . $this->bindHavingValue($val);
        }

        if (trim($sql) === '') {
            throw new \InvalidArgumentException('非法的 HAVING 条件: 空的条件段');
        }

        $this->having = ($this->having === null || $this->having === '')
            ? $sql
            : $this->having . ' ' . $boolean . ' ' . $sql;

        return $this;
    }

    /**
     * 收集 HAVING 条件的绑定值并返回占位符
     *
     * 与 bind() 的唯一区别是收集进 $havingBindings 而非 $bindings：
     * HAVING 在 SQL 文本里排在 WHERE 之后，若在调用时直接混入 $bindings，
     * 遇到 having() 先于 where() 的写法会整体错位。由 buildSelectQuery() 消费。
     *
     * @param mixed $value 绑定值（数组/对象自动转JSON）
     * @return string 占位符 '?'
     */
    protected function bindHavingValue($value)
    {
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value);
        }
        $this->havingBindings[] = $value;
        return '?';
    }

    /**
     * 影响行数
     */
    public function numRows()
    {
        return $this->numRows;
    }

    /**
     * 最后插入记录的自增 ID，无插入时为 null
     */
    public function insertId()
    {
        return $this->insertId;
    }

    /**
     * 显示错误信息
     *
     * 详细错误写入日志文件，不向页面输出；
     * 调试模式下异常携带完整SQL便于排查，生产环境脱敏。
     *
     * 本方法只负责「记日志 + 抛异常」，不清构建状态：调用方（query()/exec()/fetch()）
     * 必须把 reset() 放在 finally 里。失败路径上异常直接从本方法抛出，函数尾部的
     * 清理语句永远走不到 —— 残留的 from/where/bindings 会污染同一连接的下一次查询。
     *
     * @throw PDOException
     */
    public function error()
    {
        // 插值还原可读SQL用于日志与调试（失败时退化为占位符形式）
        try {
            $displayQuery = $this->interpolateQuery();
        } catch (\Throwable $e) {
            $displayQuery = (string)$this->query;
        }

        // 详细错误写入日志（含完整SQL），避免泄露给页面访问者
        try {
            (new Logger())->error('SQL Error: {error} | Query: {query}', [
                'error' => (string)$this->error,
                'query' => $displayQuery,
            ]);
        } catch (\Throwable $e) {
            // 日志写入失败不影响异常抛出
        }

        if ($this->debug === true) {
            throw new PDOException('数据库错误: ' . $this->error . ' | Query: ' . $displayQuery);
        }

        // 生产环境：脱敏，防止泄露SQL语句与表结构信息
        throw new PDOException('数据库操作失败');
    }

    /**
     * 获取多条记录
     *
     * @param string|null $type 返回类型（类名，走 FETCH_CLASS）；null 为关联数组
     * @param mixed $argument 类构造参数（$type 为类名时使用）
     *
     * @return mixed 返回多条记录
     * @throws \InvalidArgumentException get(true) 已废弃（改用 getSql()->get()）
     */
    public function get($type = null, $argument = null)
    {
        $this->assertNotReturnSqlFlag($type, 'get');

        $query = $this->buildSelectQuery();

        // 存储查询（插值后的可读SQL），用于调试与 getSqlLogs
        $this->_lastQuery = $this->interpolateQuery($query);
        $this->_queryType = 'select';

        return $this->query($query, true, $type, $argument);
    }

    /**
     * 分块遍历（按主键推进）
     *
     * 给「导出报表」「批量修数据」这类不能把全表读进内存的场景用：
     * 每批只取 $count 行交给回调，处理完即丢弃，内存占用与批大小成正比、与总行数无关。
     *
     * 为什么按主键推进、而不是 limit/offset：
     *   offset 分页在遍历途中一旦发生增删就会错位——已处理的行被删掉后，
     *   后续批次的 OFFSET 会跳过尚未访问的行，而且不报错。
     *   改用「WHERE 主键 > 上批末行的值」推进，增删都不影响正确性；
     *   同时避开大 OFFSET 需要先扫描前 N 行的性能问题。
     *
     * 用法：
     *   Db::table('users')->where('status', 1)->chunk(1000, function ($rows) {
     *       foreach ($rows as $row) { ... }
     *       // 返回 false 可提前结束遍历
     *   });
     *
     * 约定（改动前先读）：
     *   1. 推进顺序固定为主键升序，会覆盖（而非追加）调用前设置的 order；
     *   2. 调用前设置的 where 条件会保留，并作用于每一批；
     *   3. 内部查询跑在克隆实例上，原实例（即调用方持有的共享构建器）的构建状态
     *      由本方法在结束时统一重置，语义与 get()/first() 一致 —— 因此 chunk 之后
     *      不会有 where 残留污染后续同表查询；
     *   4. 回调抛出的异常直接向上抛，遍历中断，已处理的数据不回滚（构建状态同样会重置）。
     *
     * @param int $count 每批行数
     * @param callable $callback 接收一批数据（二维关联数组），返回 false 提前结束
     * @param string|null $column 推进用的主键列，默认 id
     * @return int 实际交给回调的总行数
     * @throws \InvalidArgumentException 每批行数小于 1 时
     * @throws \RuntimeException 结果里取不到推进列时（列名写错或被别名覆盖，继续会死循环）
     */
    public function chunk($count, callable $callback, $column = null)
    {
        $count = (int)$count;
        if ($count < 1) {
            throw new \InvalidArgumentException('chunk() 的每批行数必须大于 0');
        }

        $column = $column ?: 'id';

        // 先建连接再克隆：clone 是浅拷贝，能共享同一个 PDO 对象；
        // 若在未连接状态下克隆，每个副本都会各自 connect()，连接数会随批次数膨胀
        $this->connect();
        $template = clone $this;

        $lastValue = null;
        $processed = 0;

        try {
            while (true) {
                $query = clone $template;

                if ($lastValue !== null) {
                    $query->where($column, '>', $lastValue);
                }

                // order 用 reorder（不是 order）：推进列必须是主排序，
                // 追加写法会让调用方残留的排序排在前面，遍历顺序就不可控了；
                // limit/offset 本身是覆盖式设置，顺带清掉调用方可能残留的偏移量
                $rows = $query->reorder($column, 'ASC')->limit($count)->offset(0)->get();

                if (empty($rows)) {
                    break;
                }

                $processed += count($rows);

                $lastRow = end($rows);
                $lastValue = isset($lastRow[$column]) ? $lastRow[$column] : null;

                if ($lastValue === null) {
                    throw new \RuntimeException("chunk() 无法从结果中取得推进列 [{$column}]，请检查列名是否正确");
                }

                if (call_user_func($callback, $rows) === false) {
                    break;
                }

                // 不足一批说明已经取完，省掉一次空查询
                if (count($rows) < $count) {
                    break;
                }
            }
        } finally {
            // 查询都在克隆实例上执行，原实例的 reset() 不会被触发，
            // 必须在这里手动重置：否则调用前设置的 where 会残留在共享构建器上，
            // 让后续同表查询静默带上旧条件（比报错更难查）。
            // 放 finally 里保证回调抛异常时也不留脏状态。
            $this->reset();
        }

        return $processed;
    }

    /**
     * 获取单条记录
     *
     * @param string|null $type 返回类型（类名，走 FETCH_CLASS）；null 为关联数组
     * @param mixed $argument 类构造参数（$type 为类名时使用）
     *
     * @return mixed 返回单条记录
     * @throws \InvalidArgumentException first(true) 已废弃（改用 getSql()->first()）
     */
    public function first($type = null, $argument = null)
    {
        $this->assertNotReturnSqlFlag($type, 'first');

        $this->limit(1);
        $query = $this->buildSelectQuery();

        // 存储查询（插值后的可读SQL），用于调试与 getSqlLogs
        $this->_lastQuery = $this->interpolateQuery($query);
        $this->_queryType = 'select';

        return $this->query($query, false, $type, $argument);
    }

    /**
     * first() 的别名，用于语义更清晰的单条读取
     */
    public function one($type = null, $argument = null)
    {
        return $this->first($type, $argument);
    }

    /**
     * 通过主键查找单条记录
     * 
     * @param mixed $id 主键值
     * @param string $primaryKey 主键字段名，默认为'id'
     * @param bool $throwIfNotFound 是否在找不到时抛出异常，默认false
     * @throws \Exception 当记录不存在且$throwIfNotFound为true时
     * @return mixed|null 返回找到的记录，未找到返回null（除非设置了抛异常）
     */
    public function find($id, $primaryKey = 'id', $throwIfNotFound = false)
    {
        if (is_null($id)) {
            if ($throwIfNotFound) {
                throw new \Exception("Invalid ID: null provided");
            }
            return null;
        }
        
        $result = $this->where($primaryKey, $id)->first();
        
        if (is_null($result) && $throwIfNotFound) {
            throw new \Exception("Record not found with {$primaryKey} = {$id}");
        }
        
        return $result;
    }

    /**
     * 通过主键查找多条记录
     *
     * @param array $ids 主键值数组
     * @param string $primaryKey 主键字段名，默认为'id'
     * @return array 返回找到的记录数组
     */
    public function findMany(array $ids, $primaryKey = 'id')
    {
        if (empty($ids)) {
            return [];
        }
        
        return $this->in($primaryKey, $ids)->get();
    }

    /**
     * get() 的别名，与 one() 对称
     */
    public function many($type = null, $argument = null)
    {
        return $this->get($type, $argument);
    }


    /**
     * 构建SELECT查询SQL
     * 
     * @return string 构建好的SQL语句
     */
    /**
     * 构建 SQL 前确认已指定表名
     *
     * from 为空时若继续拼 SQL，会得到 `SELECT * FROM ` 这类残缺语句，由 MySQL
     * 报 1064；而生产环境该错误会被脱敏成「数据库操作失败」，排查时完全看不出
     * 是漏了 table()。这里提前抛用法异常，消息直接给出修复方式。
     *
     * 抛出前 reset()：没有表名的链不可能有意义，直接丢弃，避免残留条件影响
     * 调用方修正后的下一次查询。
     *
     * @return void
     * @throws \LogicException
     */
    protected function assertTableSet()
    {
        if ($this->from !== null && trim((string)$this->from) !== '') {
            return;
        }

        $this->reset();
        throw new \LogicException("未指定查询表名：请先调用 Db::table('表名') 或 from('表名')。");
    }

    protected function buildSelectQuery()
    {
        $this->assertTableSet();

        // JOIN 绑定按 SQL 文本顺序合并进 $bindings：
        // joinNode 子查询占位符（如有，位于 SELECT 列表，最先出现）
        // → JOIN ON 占位符 → 主 WHERE 占位符。
        // $subqueryBindingsCount 是 joinNode() 记录的前置复制数；消费后清零防重复合并。
        if ($this->subqueryBindingsCount > 0) {
            $head = array_slice($this->bindings, 0, $this->subqueryBindingsCount);
            $tail = array_slice($this->bindings, $this->subqueryBindingsCount);
            $this->bindings = array_merge($head, $this->joinBindings, $tail);
            $this->subqueryBindingsCount = 0;
        } else {
            $this->bindings = array_merge($this->joinBindings, $this->bindings);
        }
        $this->joinBindings = [];

        // HAVING 绑定按 SQL 文本顺序排在最后（WHERE 之后）：
        // 若在 having() 调用时直接混入 $bindings，遇到 having() 先于 where() 的写法会整体错位。
        // 消费后清空，防止同一实例重复构建时重复追加。
        if ($this->havingBindings !== []) {
            $this->bindings = array_merge($this->bindings, $this->havingBindings);
            $this->havingBindings = [];
        }

        $query = 'SELECT ' . $this->select . ' FROM ' . $this->from;

        if (!is_null($this->join)) {
            $query .= $this->join;
        }

        if (!is_null($this->where)) {
            $query .= ' WHERE ' . $this->where;
        }

        if (!is_null($this->groupBy)) {
            $query .= ' GROUP BY ' . $this->groupBy;
        }

        if (!is_null($this->having)) {
            $query .= ' HAVING ' . $this->having;
        }

        if (!is_null($this->orderBy)) {
            $query .= ' ORDER BY ' . $this->orderBy;
        }

        $hasLimit = !is_null($this->limit);
        $hasOffset = !is_null($this->offset);

        // MySQL 不支持「只有 OFFSET 没有 LIMIT」（会报 1064 语法错误），
        // 此时用最大无符号 BIGINT 占位，语义等价于「不限行数」
        if ($hasLimit || $hasOffset) {
            $query .= ' LIMIT ' . ($hasLimit ? $this->limit : '18446744073709551615');

            if ($hasOffset) {
                $query .= ' OFFSET ' . $this->offset;
            }
        }

        return $query;
    }

    /**
     * 插入数据，返回受影响行数
     *
     * 需要自增主键请用 insertGetId()；只想看 SQL 请用 getSql()->insert(...)。
     *
     * @param array  $data 单条（一维）或批量（二维）数据
     * @param string $type 插入类型：INSERT | IGNORE | REPLACE | DUPLICATE
     *
     * @return int|string 受影响行数；INSERT IGNORE 被跳过时为 0（不是失败）。
     *                    getSql() 链上返回 SQL 字符串。
     * @throws \PDOException              SQL 执行失败
     * @throws \InvalidArgumentException 参数非法（第二参不是插入类型，或传了第三个参数）
     */
    public function insert(array $data, $type = 'INSERT')
    {
        $type = $this->prepareInsert($type, func_num_args());

        $query = $this->buildInsertQuery($data, $type);

        // 表名必须在执行前捕获：query() 内部会 reset() 清空 $this->from
        $table = $this->rawTableName();

        // 存储插入数据和查询（插值后的可读SQL），用于调试与 getSqlLogs
        $this->_insertData = $data;
        $this->_lastQuery = $this->interpolateQuery($query);
        $this->_queryType = $type === 'REPLACE' ? 'replace' : 'insert';

        $affected = $this->query($query, false);

        // 失败已在 query() 内抛出异常，这里只处理成功路径
        $this->insertId = $this->pdo->lastInsertId();
        $this->dispatchChanged($table, 'insert', (int)$affected);

        return (int)$affected;
    }

    /**
     * 插入数据并返回自增主键
     *
     * 批量插入时 MySQL 只返回首行的自增值，此时语义为「首行主键」；
     * 需要行数请用 insert() 的返回值或 numRows()。
     *
     * @param array  $data 单条（一维）或批量（二维）数据
     * @param string $type 插入类型：INSERT | IGNORE | REPLACE | DUPLICATE
     *
     * @return int|string 自增主键；无自增列或被 IGNORE 跳过时为 0。
     *                    getSql() 链上返回 SQL 字符串。
     * @throws \PDOException              SQL 执行失败
     * @throws \InvalidArgumentException 参数非法（第二参不是插入类型，或传了第三个参数）
     */
    public function insertGetId(array $data, $type = 'INSERT')
    {
        $result = $this->insert($data, $type);

        // getSql() 链上 insert() 返回 SQL 字符串，原样透传
        if (is_string($result)) {
            return $result;
        }

        return (int)$this->insertId;
    }

    /**
     * 校验并规范化 insert() 的调用参数
     *
     * 抽出来是为了让 SqlSnapshot::insert() 复用同一套校验，避免两边各写一份后
     * 慢慢跑偏。$argCount 由调用方传 func_num_args()——它必须在被调函数内部取，
     * 传进来才能覆盖「第三个实参被 PHP 静默忽略」这种情况。
     *
     * @param mixed $type     插入类型
     * @param int   $argCount 调用方收到的实参个数
     * @return string 规范化后的插入类型
     * @throws \InvalidArgumentException
     */
    protected function prepareInsert($type, $argCount)
    {
        // 旧签名 insert($data, $returnSql, $type) 已不存在：
        // 第三个实参会被 PHP 静默忽略，必须主动拦下
        if ($argCount > 2) {
            throw new \InvalidArgumentException(
                'insert() 只接受 2 个参数（$data, $type），没有第三个参数。'
            );
        }

        if (is_bool($type)) {
            // 第二个参数是插入类型，不是布尔开关；不存在 insert($data, bool) 这种写法
            throw new \InvalidArgumentException(
                'insert() 没有第二个参数传布尔值的写法。第二个参数是插入类型：INSERT / IGNORE / REPLACE / DUPLICATE'
            );
        }

        return $this->normalizeInsertType($type);
    }

    /**
     * 规范化插入类型
     *
     * 非法类型直接报错：拼错时静默按 INSERT 执行会写错数据，比抛异常危险得多。
     *
     * @param string $type
     * @return string INSERT | IGNORE | REPLACE | DUPLICATE
     * @throws \InvalidArgumentException
     */
    protected function normalizeInsertType($type)
    {
        $type = strtoupper(trim((string)$type));

        // 历史写法收敛到规范值
        $aliases = [
            'INSERT IGNORE'    => 'IGNORE',
            'INSERT OR IGNORE' => 'IGNORE',
        ];
        if (isset($aliases[$type])) {
            $type = $aliases[$type];
        }

        if (!in_array($type, ['INSERT', 'IGNORE', 'REPLACE', 'DUPLICATE'], true)) {
            throw new \InvalidArgumentException(
                '不支持的插入类型：' . $type . '，可用：INSERT / IGNORE / REPLACE / DUPLICATE'
            );
        }

        return $type;
    }

    /**
     * 构建INSERT查询SQL
     * 
     * @param array $data 要插入的数据
     * @param string $type 插入类型：INSERT, INSERT IGNORE, REPLACE, DUPLICATE
     * @return string 构建好的SQL语句
     */
    protected function buildInsertQuery(array $data, $type = 'INSERT')
    {
        $this->assertTableSet();

        // 标准化插入类型，默认为标准INSERT
        $type = strtoupper($type);
        
        // 根据类型设置SQL前缀
        switch ($type) {
            case 'INSERT IGNORE':
            case 'IGNORE':
                $query = 'INSERT IGNORE INTO ' . $this->from;
                break;
            case 'INSERT OR IGNORE':
                $query = 'INSERT OR IGNORE INTO ' . $this->from;
                break;
            case 'REPLACE':
                $query = 'REPLACE INTO ' . $this->from;
                break;
            default:
        $query = 'INSERT INTO ' . $this->from;
                break;
        }

        $values = array_values($data);
        if (isset($values[0]) && is_array($values[0])) {
            // 批量插入：列名取自数据键名，必须校验防止键名注入
            $columns = array_map(function ($col) {
                return $this->validateIdentifier($col);
            }, array_keys($values[0]));
            $column = implode(', ', $columns);
            $query .= ' (' . $column . ') VALUES ';
            foreach ($values as $value) {
                $placeholders = [];
                foreach ($value as $v) {
                    $placeholders[] = $this->bind($v);
                }
                $query .= '(' . implode(', ', $placeholders) . '), ';
            }
            $query = trim($query, ', ');

            // 处理ON DUPLICATE KEY UPDATE
            if ($type === 'DUPLICATE') {
                $query .= ' ON DUPLICATE KEY UPDATE ';
                $updates = [];
                foreach ($columns as $column) {
                    $updates[] = "$column = VALUES($column)";
                }
                $query .= implode(', ', $updates);
            }
        } else {
            // 单条插入：列名取自数据键名，必须校验防止键名注入
            $columns = array_map(function ($col) {
                return $this->validateIdentifier($col);
            }, array_keys($data));
            $column = implode(', ', $columns);
            $placeholders = [];
            foreach ($data as $v) {
                $placeholders[] = $this->bind($v);
            }
            $query .= ' (' . $column . ') VALUES (' . implode(', ', $placeholders) . ')';

            // 处理ON DUPLICATE KEY UPDATE
            if ($type === 'DUPLICATE') {
                $query .= ' ON DUPLICATE KEY UPDATE ';
                $updates = [];
                foreach ($columns as $column) {
                    $updates[] = "$column = VALUES($column)";
                }
                $query .= implode(', ', $updates);
            }
        }

            return $query;
        }

    /**
     * 更新数据
     *
     * @param array $data 要更新的数据
     *
     * @return int 影响行数
     * @throws \InvalidArgumentException 传了第二个参数（旧的 $returnSql 开关）
     */
    public function update(array $data)
    {
        // 旧的 update($data, true) 已删除。PHP 对用户函数的多余实参是静默忽略的，
        // 不主动拦的话会悄悄变成真执行——本意 dry-run 却写了库。
        if (func_num_args() > 1) {
            throw new \InvalidArgumentException(
                'update() 只接受 1 个参数（$data）。只看 SQL 请用 getSql()->update($data)'
            );
        }

        $query = $this->buildUpdateQuery($data);

        // 表名必须在执行前捕获：query() 内部会 reset() 清空 $this->from
        $table = $this->rawTableName();

        // 存储更新数据和查询（插值后的可读SQL），用于调试与 getSqlLogs
        $this->_updateData = $data;
        $this->_lastQuery = $this->interpolateQuery($query);
        $this->_queryType = 'update';

        $affected = $this->query($query, false);

        // 仅在实际改变行数 > 0 时广播：rowCount 为 0 表示无匹配行或新值与旧值相同，
        // 数据未发生变化，缓存仍然有效（原生预处理下 rowCount 是"实际改变"而非"匹配"）
        if ($affected !== false && $affected > 0) {
            $this->dispatchChanged($table, 'update', (int)$affected);
        }

        return $affected;
    }

    /**
     * 构建UPDATE查询SQL
     * 
     * @param array $data 要更新的数据
     * @return string 构建好的SQL语句
     */
    protected function buildUpdateQuery(array $data)
    {
        $this->assertTableSet();

        $query = 'UPDATE ' . $this->from;

        // UPDATE ... JOIN ... ON ... SET ...：JOIN 子句位于 SET 之前，
        // 必须渲染（此前 $this->join 被静默丢弃，UPDATE+JOIN 实际不可用）
        if (!is_null($this->join)) {
            $query .= $this->join;
        }

        $query .= ' SET ';

        // SET子句的占位符在SQL文本中先于WHERE出现，但WHERE的绑定先于SET收集，
        // 因此先暂存WHERE绑定，待SET绑定完成后按SQL文本顺序合并
        $whereBindings = $this->bindings;
        $this->bindings = [];

        $values = [];
        foreach ($data as $column => $val) {
            // 列名取自数据键名，必须校验防止键名注入（如批量赋值场景）
            $values[] = $this->validateIdentifier($column) . '=' . $this->bind($val);
        }
        $query .= implode(',', $values);

        // 按SQL文本顺序合并：JOIN绑定在前，SET绑定居中，WHERE绑定在后
        $this->bindings = array_merge($this->joinBindings, $this->bindings, $whereBindings);
        $this->joinBindings = [];

        // 安全守卫：无WHERE条件的UPDATE会全表更新，必须显式确认
        if (is_null($this->where)) {
            if (!$this->allowFullTable) {
                throw new \RuntimeException('UPDATE 缺少 WHERE 条件，已阻止全表更新。如确需全表更新，请先调用 allowFullTable() 确认。');
            }
        } else {
            $query .= ' WHERE ' . $this->where;
        }

        if (!is_null($this->orderBy)) {
            $query .= ' ORDER BY ' . $this->orderBy;
        }

        if (!is_null($this->limit)) {
            $query .= ' LIMIT ' . $this->limit;
        }

        return $query;
    }

    /**
     * 删除数据
     *
     * @return int 影响行数
     * @throws \InvalidArgumentException 传了参数（旧的 $returnSql 开关）
     */
    public function delete()
    {
        if (func_num_args() > 0) {
            throw new \InvalidArgumentException(
                'delete() 不接受参数。只看 SQL 请用 getSql()->delete()'
            );
        }

        $query = $this->buildDeleteQuery();

        // 表名必须在执行前捕获：query() 内部会 reset() 清空 $this->from
        $table = $this->rawTableName();

        // 存储查询（插值后的可读SQL），用于调试与 getSqlLogs
        $this->_lastQuery = $this->interpolateQuery($query);
        $this->_queryType = 'delete';

        $affected = $this->query($query, false);

        // 同 update()：无行被删除说明数据未变，不广播
        if ($affected !== false && $affected > 0) {
            $this->dispatchChanged($table, 'delete', (int)$affected);
        }

        return $affected;
    }

    /**
     * 构建DELETE查询SQL
     * 
     * @return string 构建好的SQL语句
     */
    protected function buildDeleteQuery()
    {
        $this->assertTableSet();

        $query = 'DELETE FROM ' . $this->from;

        // 安全守卫：无WHERE条件的DELETE会全表删除，必须显式确认；
        // 如需清空整表，请显式使用 truncate() 方法
        if (is_null($this->where)) {
            if (!$this->allowFullTable) {
                throw new \RuntimeException('DELETE 缺少 WHERE 条件，已阻止全表删除。如确需清空数据表，请使用 truncate() 方法，或先调用 allowFullTable() 确认。');
            }
        } else {
            $query .= ' WHERE ' . $this->where;
        }

        if (!is_null($this->orderBy)) {
            $query .= ' ORDER BY ' . $this->orderBy;
        }

        if (!is_null($this->limit)) {
            $query .= ' LIMIT ' . $this->limit;
        }

        return $query;
    }

    /**
     * 获取当前构建的SQL语句而不执行
     *
     * 返回的是一个 SqlSnapshot 快照对象，必须再链一个执行器才产出 SQL 字符串：
     *
     *   Db::table('users')->where('id', 1)->getSql()->first();     // SELECT ...
     *   Db::table('users')->getSql()->insert(['name' => 'x']);     // INSERT ...
     *   Db::table('users')->where('id', 1)->getSql()->update([…]); // UPDATE ...
     *
     * 快照与共享实例共用同一个 PDO 句柄；取 SQL 的路径只做字符串拼接、
     * 不会碰连接，所以快照不会额外开连接。
     *
     * 构建状态整份交给快照、共享实例当场 reset：这样「取了 SQL 却没链执行器」
     * 不会把 where/bindings 留给下一次查询。
     *
     * @return SqlSnapshot
     */
    public function getSql()
    {
        $snapshot = SqlSnapshot::createFrom($this);

        // 构建状态已交给快照，共享实例不能再留着（否则下一次查询会带着残留的
        // where/bindings，轻则条件错位，重则绑定数与占位符对不上直接报错）
        $this->reset();

        return $snapshot;
    }

    /**
     * 拦住返回类型参数的误用
     *
     * 两类历史坑：
     *   1. 旧「第二参传 true 只返回 SQL」写法——PHP 对用户函数的多余实参是
     *      静默忽略的，如果只是删掉参数，update($data, true) 会悄悄变成真
     *      执行——本意 dry-run 却写了库。必须主动抛。
     *   2. get()/first() 的第二参是 PDO fetch 类型，误把主键当 $type 传进来
     *      （first($uid) 本意想 find()）时不会报错，只会静默改变取回行为。
     *      对不在 PDO::FETCH_* 常量集合内的整数主动抛错（主键恰好落在
     *      1~12 这类小值时无法与合法常量区分，属已知盲区）。
     *
     * @param mixed  $flag   调用方传进来的参数值
     * @param string $method 方法名（用于提示语）
     * @return void
     * @throws \InvalidArgumentException
     */
    protected function assertNotReturnSqlFlag($flag, $method)
    {
        if ($flag === true) {
            throw new \InvalidArgumentException(
                $method . '(true) 已废弃，只看 SQL 请用 getSql()->' . $method . '(...)'
            );
        }

        if (is_int($flag) && !in_array($flag, self::pdoFetchModes(), true)) {
            throw new \InvalidArgumentException(
                $method . '() 第二个参数是 PDO fetch 类型，' . $flag
                . ' 不是有效的 FETCH_* 常量；按主键取一条请用 find($id)'
            );
        }
    }

    /**
     * PDO::FETCH_* 常量值集合（进程内缓存一次反射结果）
     *
     * @return array
     */
    private static function pdoFetchModes()
    {
        static $modes = null;
        if ($modes === null) {
            $modes = [];
            foreach ((new \ReflectionClass('PDO'))->getConstants() as $name => $value) {
                if (strpos($name, 'FETCH_') === 0 && is_int($value)) {
                    $modes[] = $value;
                }
            }
        }
        return $modes;
    }

    /**
     * 判断表中是否存在某字段（带实例级缓存）
     *
     * 典型场景是"老表可能没有新字段，按有无字段切换 SQL 写法"。以往用户只能
     * 自己执行 SHOW COLUMNS —— 直接挂在共享单例上会重置构建器状态，暗杀掉
     * 已构建未执行的查询链（正是 table() 克隆新链要根治的问题），现在核心
     * 内置：内部走 PDO 直查，完全不经过查询构建器，天然无此风险。
     *
     * @param string $table   表名（不含前缀，自动补）
     * @param string $column  字段名
     * @param bool   $refresh 强制重新检查（刚执行过 ALTER TABLE 时用）
     * @return bool
     * @throws \InvalidArgumentException 当前驱动不支持时
     */
    public function hasColumn($table, $column, $refresh = false)
    {
        if (!array_key_exists($table, $this->columnsCache) || $refresh) {
            $this->columnsCache[$table] = $this->fetchColumnNames($table);
        }
        return in_array($column, $this->columnsCache[$table], true);
    }

    /**
     * 读取表的全部字段名（直查 PDO，不经过构建器）
     *
     * @param string $table 表名（不含前缀，自动补）
     * @return array 字段名列表；表不存在返回 []
     * @throws \InvalidArgumentException 当前驱动不支持时
     */
    protected function fetchColumnNames($table)
    {
        $full = $this->parseTable($table);
        $driver = strtolower((string)($this->config['type'] ?? 'mysql'));
        $pdo = $this->connect();
        $columns = [];

        switch ($driver) {
            case 'mysql':
            case 'mariadb':
                try {
                    $rows = $pdo->query('SHOW COLUMNS FROM ' . $full)->fetchAll(\PDO::FETCH_ASSOC);
                } catch (\PDOException $e) {
                    if (strpos($e->getCode(), '42S02') === false) {
                        throw $e; // 表不存在之外的错误照常抛出
                    }
                    $rows = []; // 表不存在：字段列表为空
                }
                foreach ($rows as $row) {
                    $columns[] = $row['Field'];
                }
                break;

            case 'sqlite':
                foreach ($pdo->query('PRAGMA table_info(' . str_replace('`', '', $full) . ')')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $columns[] = $row['name'];
                }
                break;

            case 'pgsql':
                // 去掉 pgsql 不用的反引号包裹
                $bare = trim($full, '`');
                $stmt = $pdo->prepare('SELECT column_name FROM information_schema.columns WHERE table_name = ?');
                $stmt->execute([$bare]);
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $columns[] = $row['column_name'];
                }
                break;

            case 'oracle':
            case 'oci':
                $bare = strtoupper(trim($full, '`'));
                $stmt = $pdo->prepare('SELECT column_name FROM user_tab_columns WHERE table_name = :t');
                $stmt->execute([':t' => $bare]);
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $columns[] = $row['column_name'];
                }
                break;

            default:
                throw new \InvalidArgumentException('hasColumn() 暂不支持驱动：' . $driver);
        }

        return $columns;
    }

    /**
     * 显式允许无WHERE条件的全表更新/删除
     *
     * 危险操作：调用后当前这一次 update()/delete() 将允许不带WHERE条件。
     * 仅对下一次构建生效，执行后自动恢复为禁止状态。
     *
     * @param bool $allow 是否允许
     * @return $this
     */
    public function allowFullTable($allow = true)
    {
        $this->allowFullTable = $allow;
        return $this;
    }

    /**
     * 在静默数据变更事件的作用域内执行回调
     *
     * 作用域内所有 insert/update/delete/truncate/drop/inc/dec 都不会广播 db.changed。
     * 用于批量导入、数据迁移、定时同步，以及监听器内部的维护性写入。
     *
     * 注意：只屏蔽 db.changed，模型层的 model.* 事件不受影响；
     * 如需全局屏蔽所有事件，请使用 Event::mute()。
     *
     * @param callable $callback 作用域内执行的逻辑
     * @return mixed 回调的返回值
     */
    public static function withoutEvents(callable $callback)
    {
        $previous = self::$eventsDisabled;
        self::$eventsDisabled = true;
        try {
            return $callback();
        } finally {
            self::$eventsDisabled = $previous;
        }
    }

    /**
     * 广播数据变更事件（db.changed）
     *
     * 重入保护：监听器内部再次写库（例如写审计表）会重新走到本方法，
     * 此时 $eventDepth 已大于 0，直接跳过广播，从而避免无限递归。
     * 一次顶层写入只广播一次，嵌套写入对监听器不可见。
     *
     * 结果状态隔离：监听器自己的写入跑在同一个共享实例上，会覆盖 insertId /
     * numRows / query 等结果状态；广播前后统一存取，保证外层写入的返回值不受影响。
     *
     * @param string $table 不带表前缀的逻辑表名
     * @param string $action insert|update|delete|truncate|drop
     * @param int    $affected 影响行数（DDL 恒为 0）
     * @return void
     */
    protected function dispatchChanged($table, $action, $affected = 0)
    {
        if (self::$eventsDisabled || self::$eventDepth > 0) {
            return;
        }

        // 无监听器时直接返回，避免为每次写入都构造一次 payload
        if (!Event::hasListeners('db.changed')) {
            return;
        }

        // 监听器通常会在里面写审计表，那些写入跑在同一个共享实例上，会把结果状态
        // （insertId/numRows/query/error/result）覆盖成监听器那笔的值——insert() 的
        // 返回值、numRows()、getQuery() 都会因此串味。先存后还，让外层写入的结果说话。
        $numRows = $this->numRows;
        $insertId = $this->insertId;
        $query = $this->query;
        $error = $this->error;
        $result = $this->result;

        self::$eventDepth++;
        try {
            Event::fire('db.changed', [
                'table'    => $table,
                'action'   => $action,
                'affected' => $affected,
            ]);
        } finally {
            self::$eventDepth--;

            // 监听器抛异常也要还，否则状态永远停在监听器那笔查询上
            $this->numRows = $numRows;
            $this->insertId = $insertId;
            $this->query = $query;
            $this->error = $error;
            $this->result = $result;
        }
    }

    /**
     * 当前构建器指向的、不带表前缀的逻辑表名
     *
     * 支持 'users'、'users u'、'users AS u'、'users, roles' 等形式，只取第一个表名。
     * 必须在 query() 执行前调用——query() 内部的 reset() 会清空 $this->from。
     *
     * @return string 无表名时返回空字符串
     */
    protected function rawTableName()
    {
        $from = trim((string)$this->from);
        if ($from === '') {
            return '';
        }

        $parts = preg_split('/[\s,]+/', $from);
        $name = isset($parts[0]) ? $parts[0] : '';

        // 剥离表前缀，监听器只认逻辑表名
        if ($this->prefix !== '' && strpos($name, $this->prefix) === 0) {
            $name = substr($name, strlen($this->prefix));
        }

        return $name;
    }

    /**
     * 构建表维护类语句（TRUNCATE / DROP / REPAIR / OPTIMIZE / ANALYZE / CHECK / CHECKSUM）
     *
     * 七个方法的 SQL 只有动词不同，统一从这里出，SqlSnapshot 直接复用，
     * 避免「取 SQL」那条路各拼一份、将来慢慢跑偏。
     *
     * @param string $verb 语句动词（已含 TABLE）
     * @return string 带表名的 SQL
     * @throws \LogicException 未设置表名时
     */
    protected function buildTableMaintenanceQuery($verb)
    {
        $this->assertTableSet();

        return $verb . ' ' . $this->from;
    }

    /**
     * 分析表，供优化器统计信息
     */
    public function analyze()
    {
        return $this->query($this->buildTableMaintenanceQuery('ANALYZE TABLE'), false);
    }

    /**
     * 检查表完整性
     */
    public function check()
    {
        return $this->query($this->buildTableMaintenanceQuery('CHECK TABLE'), false);
    }

    /**
     * 计算表校验和
     */
    public function checksum()
    {
        return $this->query($this->buildTableMaintenanceQuery('CHECKSUM TABLE'), false);
    }

    /**
     * 优化表（整理碎片）
     */
    public function optimize()
    {
        return $this->query($this->buildTableMaintenanceQuery('OPTIMIZE TABLE'), false);
    }

    /**
     * 修复表
     */
    public function repair()
    {
        return $this->query($this->buildTableMaintenanceQuery('REPAIR TABLE'), false);
    }

    /**
     * 清空表数据（不可回滚，且不触发 DELETE 全表守卫）
     */
    public function truncate()
    {
        // 表名必须在执行前捕获：query() 内部会 reset() 清空 $this->from
        $table = $this->rawTableName();
        $query = $this->buildTableMaintenanceQuery('TRUNCATE TABLE');

        $result = $this->query($query, false);

        // DDL 的 rowCount 不可靠（恒为 0），只看执行是否成功
        if ($result !== false) {
            $this->dispatchChanged($table, 'truncate', 0);
        }

        return $result;
    }

    /**
     * 删除表（不可回滚，请谨慎）
     */
    public function drop()
    {
        $table = $this->rawTableName();
        $query = $this->buildTableMaintenanceQuery('DROP TABLE');

        $result = $this->query($query, false);

        if ($result !== false) {
            $this->dispatchChanged($table, 'drop', 0);
        }

        return $result;
    }

    /**
     * 检查数据表是否存在
     *
     * @param string $table 表名（可选，支持带或不带前缀；不提供则使用当前设置的表名）
     * @return bool
     */
    public function is_table($table = null)
    {
        try {
            if (!empty($table)) {
                // 显式传参：校验表名并附加前缀（已含前缀时不重复添加）
                $tableName = $this->validateIdentifier($table);
                if ($this->prefix !== '' && strpos($tableName, $this->prefix) !== 0) {
                    $tableName = $this->prefix . $tableName;
                }
            } else {
                // 未传参：使用当前构建的表名（已含前缀，可能含别名或多表，取第一个表名）
                $parts = preg_split('/[\s,]+/', trim((string)$this->from));
                $tableName = $parts[0] ?? '';
            }

            if (empty($tableName)) {
                return false;
            }

            $pdo = $this->getPdo();

            // 注意：不能用 prepare('SHOW TABLES LIKE ?')。buildPdoOptions() 强制原生预处理
            // （ATTR_EMULATE_PREPARES => false），而 MySQL 的 SHOW 语句占位符在原生预处理
            // 协议下不被支持，prepare 阶段直接抛 SQLSTATE 42000，被下方 catch 静默吞掉
            // → 所有表都被判为不存在。表名已过 validateIdentifier 白名单，quote 拼接安全。
            if (($this->config['driver'] ?? 'mysql') === 'sqlite') {
                // SHOW TABLES 是 MySQL 专属语法，sqlite 走 sqlite_master 等价查询
                $stmt = $pdo->query(
                    "SELECT name FROM sqlite_master WHERE type = 'table' AND name = " . $pdo->quote($tableName)
                );
                return $stmt ? $stmt->fetch(\PDO::FETCH_ASSOC) !== false : false;
            }

            $stmt = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($tableName));
            return $stmt ? $stmt->rowCount() > 0 : false;
        } catch (\Throwable $e) {
            // 表被删/未安装/连接失败都是高频正常路径，默认完全静默；
            // debug 下留一行日志，避免「表明明存在却判 false」时无从下手
            if (!empty($this->config['debug'])) {
                error_log('[startmvc][is_table] ' . $e->getMessage());
            }
            return false;
        }
    }

    /**
     * 开启事务 / 闭包式原子执行
     *
     * 两种用法：
     *   1. 无参 → 开启事务，返回 bool（支持嵌套，内层用 SAVEPOINT）
     *   2. 传闭包 → 包裹执行，闭包正常返回则提交、抛异常则自动回滚并透传异常，
     *      返回闭包的返回值。示例：
     *        $id = Db::transaction(function ($db) {
     *            $db->table('orders')->insert([...]);
     *            return $db->insertId();
     *        });
     *
     * 计数器语义（改动前务必先读）：
     *   transactionCount 必须始终 >= 0，且只在事务真正开启后才递增。
     *   一旦它变成负数，`transaction()` 里判断「是否最外层」的条件就会失真，
     *   导致 beginTransaction 被静默跳过——事务整体失效且不报错。
     *   所以：commit()/rollBack() 入口先挡负数；beginTransaction() 成功后才赋值计数。
     *
     * @param callable|null $callback 闭包，接收当前 DbCore 实例作为参数
     * @return bool|mixed 无参时返回 bool；传闭包时返回闭包的返回值
     * @throws \InvalidArgumentException 参数既不是 null 也不是可调用对象时
     */
    public function transaction($callback = null)
    {
        // 确保连接已建立（延迟连接设计下pdo可能为null）
        $this->connect();

        if ($callback !== null) {
            if (!is_callable($callback)) {
                throw new \InvalidArgumentException('transaction() 的参数必须是可调用的闭包');
            }
            return $this->runInTransaction($callback);
        }

        // 嵌套：只建保存点，不动计数器以外的东西
        if ($this->transactionCount > 0) {
            $this->pdo->exec('SAVEPOINT trans' . ($this->transactionCount + 1));
            $this->transactionCount++;
            return true;
        }

        // 最外层：真正开启事务。beginTransaction 失败会抛异常，
        // 此时计数器保持 0，不留下「计数说有事务、实际没有」的错位状态
        $this->pdo->beginTransaction();
        $this->transactionCount = 1;
        return true;
    }

    /**
     * 提交事务
     *
     * 嵌套层提交只释放本层保存点，最外层才真正 commit。
     *
     * @return bool 没有活动事务时返回 false（不抛异常、不污染计数器）
     */
    public function commit()
    {
        if ($this->transactionCount <= 0) {
            return false;
        }

        $this->connect();

        if ($this->transactionCount === 1) {
            $this->transactionCount = 0;
            return $this->pdo->commit();
        }

        // 先释放保存点再递减，保证 RELEASE 的目标就是本层建的 savepoint
        $this->pdo->exec('RELEASE SAVEPOINT trans' . $this->transactionCount);
        $this->transactionCount--;
        return true;
    }

    /**
     * 回滚事务
     *
     * 嵌套层回滚到本层保存点（不释放，由外层决定去留），最外层才真正 rollBack。
     *
     * @return bool 没有活动事务时返回 false（不抛异常、不污染计数器）
     */
    public function rollBack()
    {
        if ($this->transactionCount <= 0) {
            return false;
        }

        $this->connect();

        if ($this->transactionCount === 1) {
            $this->transactionCount = 0;
            return $this->pdo->rollBack();
        }

        $this->pdo->exec('ROLLBACK TO trans' . $this->transactionCount);
        $this->transactionCount--;
        return true;
    }

    /**
     * 闭包式事务的实际执行体
     *
     * 注意回滚本身也可能失败（连接已断、savepoint 丢失）。那种情况下
     * 不能让它盖掉业务异常——原始异常才是调用方需要看到的，
     * 回滚失败只记入 $error 供排查。
     *
     * @param callable $callback
     * @return mixed 闭包的返回值
     * @throws \Throwable 原样透传闭包抛出的异常
     */
    protected function runInTransaction($callback)
    {
        $this->transaction();

        try {
            $result = call_user_func($callback, $this);
            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            try {
                $this->rollBack();
            } catch (\Throwable $rollbackError) {
                $this->error = '事务回滚失败: ' . $rollbackError->getMessage();
            }
            throw $e;
        }
    }

    /**
     * 当前是否处于事务中
     *
     * @return bool
     */
    public function inTransaction()
    {
        return $this->transactionCount > 0;
    }

    /**
     * 执行SQL语句
     *
     * @return mixed
     */
    public function exec()
    {
        if (is_null($this->query)) {
            return null;
        }

        // 确保连接已建立（延迟连接设计下pdo可能为null）
        $this->connect();

        $failed = false;
        try {
            $stmt = $this->pdo->prepare($this->query);
            $this->bindValues($stmt);
            $stmt->execute();

            // 原始SQL写入同样要让查询缓存失效（只读语句不浪费一次文件写）
            if (!$this->isSelectStatement($this->query)) {
                $this->bumpQueryCacheEpoch();
            }

            return $stmt->rowCount();
        } catch (PDOException $e) {
            $failed = true;
            $this->error = $e->getMessage();
            $this->numRows = 0;
            $this->error();
        } finally {
            // 模式一（原生SQL）执行完毕后清理构建状态与绑定参数，
            // 防止残留 bindings 污染同连接的后续构建器查询（占位符与绑定数错位）
            $this->reset();
            // 成功路径消费掉这条语句（重复 exec()/fetch() 返回 null，不会二次执行）；
            // 失败路径保留 $this->query，让 getQuery() 拿到出错的那条 SQL —— 与
            // query() 的失败语义保持一致（那边也只清构建状态，不清 query）。
            if (!$failed) {
                $this->query = null;
            }
        }
    }

    /**
     * 获取查询结果
     * 
     * @param string $type 返回类型
     * @param string $argument 参数
     * @param bool   $all 是否获取所有结果
     *
     * @return mixed
     */
    public function fetch($type = null, $argument = null, $all = false)
    {
        if (is_null($this->query)) {
            return null;
        }

        // 确保连接已建立（延迟连接设计下pdo可能为null）
        $this->connect();

        $failed = false;
        try {
            $stmt = $this->pdo->prepare($this->query);
            $this->bindValues($stmt);
            $stmt->execute();
        } catch (PDOException $e) {
            $failed = true;
            $this->error = $e->getMessage();
            $this->numRows = 0;
            $this->error();
        } finally {
            // 模式一（原生SQL）执行完毕后清理构建状态与绑定参数，
            // 防止残留 bindings 污染同连接的后续构建器查询（占位符与绑定数错位）
            $this->reset();
            // 成功路径消费掉这条语句（重复 exec()/fetch() 返回 null，不会二次执行）；
            // 失败路径保留 $this->query，让 getQuery() 拿到出错的那条 SQL —— 与
            // query() 的失败语义保持一致（那边也只清构建状态，不清 query）。
            if (!$failed) {
                $this->query = null;
            }
        }

        $type = $this->getFetchType($type);
        if ($type === PDO::FETCH_CLASS) {
            $stmt->setFetchMode($type, $argument);
        } else {
            $stmt->setFetchMode($type);
        }

        $result = $all ? $stmt->fetchAll() : $stmt->fetch();
        $this->numRows = is_array($result) ? count($result) : ($result === false ? 0 : 1);
        return $result;
    }

    /**
     * 取回全部结果集
     */
    public function fetchAll($type = null, $argument = null)
    {
        return $this->fetch($type, $argument, true);
    }

    /**
     * 执行SQL查询
     * 
     * @param string     $query SQL查询语句
     * @param array|bool $all 是否获取所有结果
     * @param string     $type 返回类型
     * @param string     $argument 参数
     *
     * @return $this|mixed
     */
    public function query($query, $all = true, $type = null, $argument = null)
    {
        // 确保数据库连接已建立
        if ($this->pdo === null) {
            $this->connect();
        }

        // 初始化查询相关的属性
        $this->query = null;
        $this->error = null;
        $this->result = [];
        $this->numRows = 0;

        // 记录SQL开始执行时间
        $startTime = microtime(true);

        // 模式一：原始SQL + 绑定参数（仅保存语句与参数，配合 exec()/fetch() 执行）
        // 例: query('SELECT * FROM users WHERE id=?', [1])->fetch()
        if (is_array($all) || func_num_args() === 1) {
            // 先清理上一次调用可能残留的构建状态与绑定参数
            $this->reset();
            $this->query = $query;
            if (is_array($all)) {
                $this->bindings = array_values($all);
            }
            $this->logSql($this->interpolateQuery($query, $this->bindings), $this->bindings, microtime(true) - $startTime);
            return $this;
        }

        try {
            // 模式二：执行构建器生成的SQL（真预处理）
            $this->query = preg_replace('/\s\s+|\t\t+/', ' ', trim($query));

            // 判断是否为返回结果集的语句
            $isSelect = $this->isSelectStatement($this->query);

            $type = $this->getFetchType($type);

            // 查询缓存：键必须包含「连接标识 + 完整 SQL + 绑定参数」
            //   - 只有 SQL：不同参数会命中同一缓存；
            //   - 没有连接标识：多个库共用 cachedir 时会串味（A 库的结果被 B 库读到）。
            $cacheKey = $this->cacheNamespace() . '|' . $this->query . '|' . serialize($this->bindings);
            $cached = ['hit' => false, 'data' => null];
            if ($isSelect && !is_null($this->cache) && $type !== PDO::FETCH_CLASS) {
                // fetch() 用 hit 标记而不是「null/false 代表未命中」，
                // 查询结果本身就是 false（单行无记录）时也能正常缓存
                $cached = $this->cache->fetch($cacheKey, true);
            }

            if ($cached['hit']) {
                // 缓存命中
                $this->result = $cached['data'];
                $this->numRows = is_array($this->result)
                    ? count($this->result)
                    : (($this->result === false || $this->result === null || $this->result === '') ? 0 : 1);

                $currentJoinNodes = $this->joinNodes;
                if (!empty($currentJoinNodes) && is_array($this->result)) {
                    $this->result = $this->nodeParser($this->result);
                }
            } else {
                // 真预处理执行
                try {
                    $stmt = $this->pdo->prepare($this->query);
                    $this->bindValues($stmt);
                    $stmt->execute();
                } catch (PDOException $e) {
                    $this->cache = null;
                    $this->numRows = 0;
                    $this->error = $e->getMessage();
                    $this->error();
                }

                if ($isSelect) {
                    if ($type === PDO::FETCH_CLASS) {
                        $stmt->setFetchMode($type, $argument);
                    } else {
                        $stmt->setFetchMode($type);
                    }
                    $this->result = $all ? $stmt->fetchAll() : $stmt->fetch();

                    // 正确设置numRows - 对于SELECT查询，使用结果数量
                    if ($this->result !== false) {
                        if ($all && is_array($this->result)) {
                            $this->numRows = count($this->result);
                        } else if (!$all && $this->result !== false) {
                            $this->numRows = 1;
                        } else {
                            $this->numRows = 0;
                        }
                    } else {
                        $this->numRows = 0;
                    }

                    // 处理子节点查询结果
                    $currentJoinNodes = $this->joinNodes;
                    if (!empty($currentJoinNodes) && is_array($this->result)) {
                        $this->result = $this->nodeParser($this->result);
                    }

                    if (!is_null($this->cache) && $type !== PDO::FETCH_CLASS) {
                        $this->cache->setCache($cacheKey, $this->result);
                    }
                } else {
                    // 非SELECT查询（INSERT、UPDATE、DELETE等），rowCount()返回影响行数
                    $this->result = $stmt->rowCount();
                    $this->numRows = $this->result;

                    // 数据可能已变：递增查询缓存代际号，让所有旧缓存文件整体失联。
                    // 未启用查询缓存（没有 db.epoch）时这里只做一次 is_file 探测。
                    $this->bumpQueryCacheEpoch();
                }
            }

            $this->cache = null;

            // 计算执行时间并记录SQL（日志记录插值后的可读SQL）
            $executionTime = microtime(true) - $startTime;
            $this->logSql($this->interpolateQuery(), $this->bindings, $executionTime);

            $this->queryCount++;

            return $this->result;
        } finally {
            // 执行结束（含异常路径）统一清理构建状态：一次 SQL 错误后若残留
            // from/where/bindings，同一连接上后续所有查询都会跟着失败（catch 里的
            // error() 直接抛出，函数尾部的清理语句永远走不到，所以必须放 finally）。
            // 注意：只清构建状态，保留结果状态（numRows, insertId, query, error, result）
            $this->reset();
        }
    }

    /**
     * 校验SQL标识符（表名/字段名），防止标识符注入
     *
     * 允许的形式: field、table.field、`field`、table.*
     * 可选允许: 别名（field AS alias / field alias）、简单函数形式（MAX(field)、COUNT(*)）
     *
     * @param string $identifier 标识符
     * @param bool $allowFunction 是否允许简单函数形式
     * @param bool $allowAlias 是否允许别名
     * @return string 校验通过后原样返回
     * @throws \InvalidArgumentException 标识符非法时抛出
     */
    protected function validateIdentifier($identifier, $allowFunction = false, $allowAlias = false)
    {
        $identifier = trim((string)$identifier);

        // 标准标识符: field / table.field / `field` / table.*
        $standard = '/^`?[A-Za-z_][A-Za-z0-9_]*`?(\.(`?[A-Za-z_][A-Za-z0-9_]*`?|\*))?$/';
        if (preg_match($standard, $identifier)) {
            return $identifier;
        }

        // 别名形式: field AS alias / field alias
        if ($allowAlias && preg_match('/^(.+?)\s+(?:AS\s+)?([A-Za-z_][A-Za-z0-9_]*)$/i', $identifier, $m)) {
            $this->validateIdentifier($m[1], $allowFunction, false);
            return $identifier;
        }

        // 简单函数形式: FUNC(field) / FUNC(*) / FUNC('str') / FUNC(123)
        if ($allowFunction && preg_match('/^[A-Za-z_][A-Za-z0-9_]*\(\s*(\*|`?[A-Za-z_][A-Za-z0-9_]*`?(\.[A-Za-z_][A-Za-z0-9_]*)?|\'[^\']*\'|"[^"]*"|[0-9]+(\.[0-9]+)?)\s*\)$/', $identifier)) {
            return $identifier;
        }

        throw new \InvalidArgumentException('非法的SQL标识符: ' . $identifier);
    }

    /**
     * 记录 FROM/JOIN 表的别名声明（'users u' / 'users AS u'）
     *
     * - tableAliases：别名集合，原生 ON 条件里的别名引用不做前缀替换；
     * - tableAliasOf：表名 => 别名，表一旦取了别名 SQL 就只认别名，
     *   原生 ON 引用其原名时须替换为别名而不是补前缀。
     *
     * @param string $table 表名（可能带别名）
     * @return void
     */
    protected function collectTableAlias($table)
    {
        if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s+(?:AS\s+)?([A-Za-z_][A-Za-z0-9_]*)$/i', trim((string)$table), $m)) {
            $this->tableAliases[$m[2]] = true;
            $this->tableAliasOf[$m[1]] = $m[2];
        }
    }

    /**
     * 原生 ON 条件里的表名统一补前缀
     *
     * join() 的原生 ON 写法（如 'user.id = article.user_id'）原先原样拼进 SQL，
     * 表名不带前缀导致查询失败。替换规则：
     *   - 引号内的字符串（'v1.2'）与反引号标识符原样保留，不做替换；
     *   - 三段式库名限定（db.tbl.col）视为跨库引用，不动；
     *   - 已带前缀（ai_user.id）与别名引用（u.id）不动；
     *   - 引用了「带别名的表」的原名时替换为其别名（表取别名后原名失效）；
     *   - 其余裸表名补 $this->prefix。
     *
     * @param string|null $condition ON 条件
     * @return string
     */
    protected function applyTablePrefix($condition)
    {
        $condition = (string)$condition;
        if ($this->prefix === '' || $condition === '') {
            return $condition;
        }

        // 按引号切段（PREG_SPLIT_DELIM_CAPTURE 保留引号段），只处理引号外文本
        $segments = preg_split('/(\'[^\']*\'|"[^"]*")/', $condition, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($segments as $i => $seg) {
            if ($i % 2 === 1) {
                continue; // 奇数位是引号段，原样保留
            }
            $segments[$i] = preg_replace_callback(
                // 第二段后的否定前瞻必须允许吞掉部分字面量回溯：(?!\s*\.) 会被
                // 「logs 回退成 log」绕过（db.tbl.col 被误判成 db.tbl 段），故写成
                // (?![A-Za-z0-9_]*\s*\.)，任何截断位置再接 . 都拒绝
                '/(?<![\w$`\'.])([A-Za-z_][A-Za-z0-9_]*)\s*\.\s*(\*|[A-Za-z_][A-Za-z0-9_]*)(?![A-Za-z0-9_]*\s*\.)/',
                function ($m) {
                    $tbl = $m[1];
                    if (isset($this->tableAliasOf[$tbl])) {
                        // 带别名的表只能用别名引用：原名替换为别名
                        return $this->tableAliasOf[$tbl] . '.' . $m[2];
                    }
                    if (isset($this->tableAliases[$tbl]) || strpos($tbl, $this->prefix) === 0) {
                        return $m[0];
                    }
                    return $this->prefix . $m[0];
                },
                $seg
            );
        }

        return implode('', $segments);
    }

    /**
     * 解析表名并附加前缀，支持别名写法（'users u' 或 'users AS u'）
     *
     * @param string $table 表名
     * @return string 带前缀的表名（含别名）
     */
    protected function parseTable($table)
    {
        $table = trim((string)$table);

        // 支持别名: 'users u' 或 'users AS u'
        if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s+(?:AS\s+)?([A-Za-z_][A-Za-z0-9_]*)$/i', $table, $m)) {
            return $this->prefix . $m[1] . ' ' . $m[2];
        }

        return $this->prefix . $this->validateIdentifier($table);
    }

    /**
     * 转义字符串
     *
     * 安全说明：始终使用 PDO::quote（依赖连接的字符集设置），
     * 不再使用 addslashes 降级方案——后者不感知连接编码，
     * 在 GBK 等多字节字符集下存在宽字节注入风险。
     *
     * @param $data 要转义的数据
     *
     * @return string|int
     */
    public function escape($data)
    {
        if ($data === null) {
            return 'NULL';
        }

        if (is_int($data)) {
            return $data;
        }

        if (is_float($data)) {
            // NAN/INF 直接拼接会产生非法SQL，拒绝
            if (!is_finite($data)) {
                throw new \InvalidArgumentException('非法的浮点数值（NAN/INF）');
            }
            return $data;
        }

        if (is_bool($data)) {
            return $data ? 1 : 0;
        }

        // 如果是数组或对象，转换为JSON字符串
        if (is_array($data) || is_object($data)) {
            $data = json_encode($data);
        }

        // quote 依赖连接的字符集设置，必须确保连接存在
        if ($this->pdo === null) {
            $this->connect();
        }

        $quoted = $this->pdo->quote((string)$data);
        if ($quoted === false) {
            throw new \RuntimeException('数据转义失败，请检查字符编码是否与数据库连接字符集一致');
        }

        return $quoted;
    }

    /**
     * 收集一个绑定参数并返回占位符
     *
     * 真预处理核心：构建器各方法用 ? 占位符替代内联转义值，
     * 执行时通过 bindValue 绑定，从机制上杜绝注入。
     *
     * @param mixed $value 绑定值（数组/对象自动转JSON）
     * @return string 占位符 '?'
     */
    protected function bind($value)
    {
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value);
        }
        $this->bindings[] = $value;
        return '?';
    }

    /**
     * 收集 JOIN ON 值形式的绑定参数并返回占位符
     *
     * 与 bind() 的唯一区别是收集进 $joinBindings 而非 $bindings：
     * JOIN 绑定必须在构建时按 SQL 文本顺序（JOIN 在 WHERE/SET 之前）插入，
     * 若在 join() 调用时直接混入 $bindings，遇到 where() 先于 join() 调用的
     * 写法会整体错位。由 buildSelectQuery()/buildUpdateQuery() 消费。
     *
     * @param mixed $value 绑定值（数组/对象自动转JSON）
     * @return string 占位符 '?'
     */
    protected function bindJoinValue($value)
    {
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value);
        }
        $this->joinBindings[] = $value;
        return '?';
    }

    /**
     * 批量合并绑定参数
     *
     * @param array $values 绑定值数组
     * @return void
     */
    protected function mergeBindings(array $values)
    {
        foreach ($values as $value) {
            $this->bind($value);
        }
    }

    /**
     * 将当前绑定参数按类型绑定到 PDOStatement
     *
     * @param \PDOStatement $stmt 预处理语句
     * @param array|null $bindings 绑定参数（默认使用当前收集的）
     * @return void
     */
    protected function bindValues($stmt, $bindings = null)
    {
        $bindings = $bindings ?? $this->bindings;
        foreach ($bindings as $i => $value) {
            $stmt->bindValue($i + 1, $value, $this->getPdoParamType($value));
        }
    }

    /**
     * 获取值对应的 PDO 参数类型
     *
     * @param mixed $value 值
     * @return int PDO::PARAM_* 常量
     */
    protected function getPdoParamType($value)
    {
        if (is_int($value)) {
            return PDO::PARAM_INT;
        }
        if (is_bool($value)) {
            return PDO::PARAM_BOOL;
        }
        if (is_null($value)) {
            return PDO::PARAM_NULL;
        }
        // 浮点数与字符串统一按字符串绑定，MySQL会自动类型转换
        return PDO::PARAM_STR;
    }

    /**
     * 将SQL中的 ? 占位符插值还原为可读SQL（仅用于调试输出/日志/getSql）
     *
     * 使用偏移量扫描，正确处理值本身含 ? 的情况。
     *
     * @param string|null $sql 含占位符的SQL（默认当前查询）
     * @param array|null $bindings 绑定参数（默认当前收集的）
     * @return string 可读SQL
     */
    protected function interpolateQuery($sql = null, $bindings = null)
    {
        $sql = $sql ?? (string)$this->query;
        $bindings = $bindings ?? $this->bindings;

        if (empty($bindings) || strpos($sql, '?') === false) {
            return $sql;
        }

        $offset = 0;
        foreach ($bindings as $binding) {
            $pos = strpos($sql, '?', $offset);
            if ($pos === false) {
                break;
            }
            $replacement = (string)$this->escape($binding);
            $sql = substr_replace($sql, $replacement, $pos, 1);
            $offset = $pos + strlen($replacement);
        }

        return $sql;
    }

    /**
     * 设置查询缓存
     *
     * 缓存「写后自动失效」的实现方式：启用时在缓存目录建立代际文件 db.epoch，
     * 之后任何 insert/update/delete/truncate/drop 以及原始 SQL 写操作都会递增代际号，
     * 缓存文件名里带代际号，旧文件因此整体失联（不需要手工登记表名）。
     *
     * 注意与 config/cache.php 的 autoFlushTag 区分：后者只作用于 Cache 标签缓存
     * （Cache::store()->flushTag()），对本方法的查询缓存无效。
     *
     * @param int|null $time 缓存时间（秒），null表示使用默认配置
     *
     * @return $this
     */
    public function cache($time = null)
    {
        // 如果未指定缓存时间，则使用配置中的默认值
        if ($time === null) {
            // 优先使用数据库配置中的cacheTime
            if (!empty($this->config['cachetime'])) {
                $time = $this->config['cachetime'];
            } else {
                // 如果数据库配置中没有设置，使用缓存配置中的defaultTime
                $cacheConfig = config('cache');
                $time = $cacheConfig['file']['cacheTime'] ?? 3600; // 默认1小时
            }
        }

        $cacheDir = $this->queryCacheDir();

        // 确保缓存目录存在
        if (!file_exists($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }

        // 首次使用时才建立代际文件：没用到查询缓存的站点，写库路径零额外开销
        DbCache::ensureEpochFor($cacheDir);

        // 使用DbCache类创建缓存实例
        $this->cache = new DbCache($cacheDir, (int)$time, $this->debug);

        return $this;
    }

    /**
     * 查询缓存目录
     *
     * 优先取数据库配置的 cachedir，否则回落到 config/cache.php 的 file.cacheDir。
     *
     * @return string
     */
    protected function queryCacheDir()
    {
        if (!empty($this->config['cachedir'])) {
            return rtrim($this->config['cachedir'], '/\\');
        }

        $cacheConfig = config('cache');
        $dir = $cacheConfig['file']['cacheDir'] ?? 'db/';

        return rtrim(CACHE_PATH . $dir, '/\\');
    }

    /**
     * 查询缓存的连接命名空间
     *
     * 缓存键里必须能区分「读的是哪个库」，否则多个数据库共用同一个 cachedir
     * （本项目四个驱动默认都指向 runtime/db/）时，同一条 SQL 会互相命中对方的结果。
     *
     * @return string
     */
    protected function cacheNamespace()
    {
        $config = is_array($this->config) ? $this->config : [];

        return md5(implode('|', [
            $config['driver'] ?? '',
            $config['host'] ?? '',
            $config['port'] ?? '',
            $config['database'] ?? '',
            (string)$this->prefix,
        ]));
    }

    /**
     * 递增查询缓存代际号（写库后调用）
     *
     * 失败不能影响写库结果，因此内部吞掉异常；代际文件不存在时是空操作。
     *
     * @return void
     */
    protected function bumpQueryCacheEpoch()
    {
        try {
            DbCache::bumpEpochFor($this->queryCacheDir());
        } catch (\Throwable $e) {
            if ($this->debug) {
                error_log('[startmvc][DbCore] 查询缓存失效失败: ' . $e->getMessage());
            }
        }
    }

    /**
     * 判断SQL是否为返回结果集的语句
     *
     * @param string $sql
     * @return bool
     */
    protected function isSelectStatement($sql)
    {
        $sql = ltrim((string)$sql);

        foreach (['select', 'show', 'describe', 'desc', 'explain', 'optimize', 'check', 'repair', 'checksum', 'analyze'] as $keyword) {
            if (stripos($sql, $keyword) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * 本实例累计执行的查询次数
     */
    public function queryCount()
    {
        return $this->queryCount;
    }

    /**
     * 当前查询语句（未经预处理绑定）
     */
    public function getQuery()
    {
        return $this->query;
    }

    /**
     * 析构函数，释放PDO实例
     *
     * @return void
     */
    public function __destruct()
    {
        $this->pdo = null;
    }

    /**
     * 重置查询参数
     *
     * @return void
     */
    protected function reset()
    {
        $this->select = '*';
        $this->from = null;
        $this->where = null;
        $this->limit = null;
        $this->offset = null;
        $this->orderBy = null;
        $this->groupBy = null;
        $this->having = null;
        $this->havingBindings = []; // HAVING 值绑定（构建时按序合并进 bindings，未消费也必须清）
        $this->join = null;
        $this->joinBindings = []; // JOIN 值绑定（构建时按序合并进 bindings，未消费也必须清）
        $this->subqueryBindingsCount = 0; // joinNode 前置复制计数
        $this->grouped = false;
        $this->joinNodes = []; // 重置子节点查询配置
        $this->tableAliases = []; // 重置别名集合（原生 ON 条件补前缀用）
        $this->tableAliasOf = []; // 重置表名 => 别名映射
        $this->allowFullTable = false; // 全表操作确认仅对当次生效
        $this->bindings = []; // 清空绑定参数
        // 注意：不重置 numRows, insertId, query, error, result，这些是查询结果状态
    }

    /**
     * 把当前全部实例状态复制到另一个构建器（SqlSnapshot 用）
     *
     * 用 get_object_vars() 而不是逐个属性赋值：父类将来新增构建属性时会自动
     * 带上，不会因为漏写一行让快照少一个 where 条件或绑定参数。
     *
     * @param DbCore $target 目标构建器（同类或子类）
     * @return void
     */
    protected function copyStateTo(DbCore $target)
    {
        foreach (get_object_vars($this) as $name => $value) {
            $target->$name = $value;
        }
    }

    /**
     * 重置所有状态（包括查询结果）
     *
     * @return void
     */
    protected function resetAll()
    {
        $this->reset();
        $this->numRows = 0;
        $this->insertId = null;
        $this->query = null;
        $this->error = null;
        $this->result = [];
        $this->transactionCount = 0;
    }

    /**
     * 获取获取结果的类型
     * 
     * @param  $type 类型
     *
     * @return int
     */
    protected function getFetchType($type)
    {
        return $type === 'class'
            ? PDO::FETCH_CLASS
            : ($type === 'object'
                ? PDO::FETCH_OBJ
                : PDO::FETCH_ASSOC);
    }

    /**
     * 优化选择的字段
     *
     * @param string $fields 字段
     *
     * @return void
     */
    private function optimizeSelect($fields)
    {
        $this->select = $this->select === '*'
            ? $fields
            : $this->select . ', ' . $fields;
    }

    /**
     * 记录SQL查询日志
     *
     * 受 database.log_sql 控制：0 关闭 / 1 只记写操作 / 2 全部记录（默认）。
     * 只记写操作的档位按 SQL 首词判断，读类语句（SELECT/SHOW/EXPLAIN…）跳过。
     * log_sql_max 限制保留条数，超出丢弃最旧的——CLI 长跑脚本里 SQL 日志是
     * 静态数组，不设上限会一直涨。
     *
     * @param string $sql SQL语句（已插值）
     * @param array $params 绑定参数
     * @param float $executionTime 执行时间（秒）
     * @return void
     */
    protected function logSql($sql, $params = [], $executionTime = 0)
    {
        if ($this->logSqlLevel === 0) {
            return;
        }

        // level=1：只记写操作，读类语句直接跳过
        if ($this->logSqlLevel === 1
            && preg_match('/^\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|WITH)\b/i', (string)$sql)) {
            return;
        }

        self::$sqlLogs[] = [
            'sql' => $sql,
            'params' => $params,
            'time' => number_format($executionTime * 1000, 2) . 'ms', // 转换为毫秒
            'timestamp' => microtime(true)
        ];

        // 超出上限时丢最旧的，保留最近 log_sql_max 条
        if ($this->logSqlMax > 0 && count(self::$sqlLogs) > $this->logSqlMax) {
            self::$sqlLogs = array_slice(self::$sqlLogs, -$this->logSqlMax);
        }
    }
    
    /**
     * 本请求内全部 SQL 日志
     */
    public static function getSqlLogs()
    {
        return self::$sqlLogs;
    }



    /**
     * 获取单个字段的值
     * @param string $column 字段名
     * @return mixed
     */
    public function value($column)
    {
        $this->select($this->validateIdentifier($column, true));
        $result = $this->first();
        if ($result && is_array($result) && isset($result[$column])) {
            return $result[$column];
        }
        return null;
    }

    /**
     * 获取指定列的所有值
     * @param string $column 要获取的字段名
     * @param string|null $key 作为返回数组索引的字段名
     * @return array
     */
    public function column($column, $key = null)
    {
        $this->validateIdentifier($column, true);
        if (!is_null($key)) {
            // 如果提供了$key参数，选择两个字段并构建关联数组
            $this->select(implode(', ', [$this->validateIdentifier($key, true), $column]));
            $result = $this->get();

            if (is_array($result)) {
                // 使用array_column构建键值对数组
                return array_column($result, $column, $key);
            }

            return $result;
        } else {
            // 如果只提供了$column参数，直接使用PDO::FETCH_COLUMN获取结果
            $this->select($column);

            // 构建查询并捕获绑定参数（reset会清空构建状态）
            $query = $this->buildSelectQuery();
            $bindings = $this->bindings;
            $this->reset();
            $this->query = $query;

            // 确保连接已建立（延迟连接设计下pdo可能为null）
            $this->connect();
            $stmt = $this->pdo->prepare($query);
            $this->bindValues($stmt, $bindings);
            $stmt->execute();

            return $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
        }
    }

    /**
     * 获取最后执行的SQL语句
     * @param bool $withTime 是否包含执行时间
     * @return string|array 最后执行的SQL语句
     */
    public static function lastQuery($withTime = false)
    {
        $logs = self::getSqlLogs();
        if (empty($logs)) {
            return '';
        }
        
        $last = end($logs);
        
        if ($withTime) {
            return [
                'sql' => $last['sql'],
                'time' => $last['time'],
                'timestamp' => $last['timestamp']
            ];
        }
        
        return $last['sql'];
    }

    /**
     * 构建自增 / 自减 / 取反的 UPDATE 语句
     *
     * 三种操作只有 SET 表达式不同，统一从这里出，SqlSnapshot 直接复用。
     * $count 在 inc()/dec() 上有 int 类型约束，直接拼进 SQL 是安全的。
     *
     * @param string   $column   列名
     * @param string   $operator '+' | '-' | '!'（取反）
     * @param int|null $count    步长（取反时为 null）
     * @return string 带占位符的 SQL
     * @throws \LogicException 未设置表名时
     */
    protected function buildCounterQuery($column, $operator, $count = null)
    {
        $this->assertTableSet();
        $column = $this->validateIdentifier($column);

        $query = "UPDATE {$this->from} SET {$column} = ";

        if ($operator === '!') {
            $query .= "!{$column}";
        } else {
            $query .= "{$column} {$operator} {$count}";
        }

        if (!is_null($this->where)) {
            $query .= ' WHERE ' . $this->where;
        }

        return $query;
    }

    /**
     * 布尔值取反（0变1，1变0）
     * 
     * @param string $column 列名
     * @return int|bool 影响的行数或失败时返回false
     */
    public function invert($column)
    {
        $query = $this->buildCounterQuery($column, '!');

        // 存储查询（插值后的可读SQL），用于调试与 getSqlLogs
        $this->_lastQuery = $this->interpolateQuery($query);
        $this->_queryType = 'update';

        return $this->query($query, false);
    }

    /**
     * invert() 的别名
     */
    public function toggle($column)
    {
        return $this->invert($column);
    }

    /**
     * 更新记录的时间戳字段
     * 类似Laravel的touch方法，用于更新updated_at等时间戳字段
     * 
     * @param string|array $columns 要更新的时间戳字段，默认为'updated_at'
     * @return int|bool 影响的行数或失败时返回false
     */
    public function touch($columns = 'updated_at')
    {
        $data = [];
        $timestamp = date('Y-m-d H:i:s');
        
        if (is_string($columns)) {
            $columns = [$columns];
        }
        
        foreach ($columns as $column) {
            $data[$column] = $timestamp;
        }
        
        return $this->update($data);
    }

    /**
     * 列值递增更新
     * 
     * @param string $column 列名
     * @param int $count 递增的数值，默认为1
     * @return int|bool 影响的行数或失败时返回false
     */
    public function inc($column, int $count = 1)
    {
        $table = $this->rawTableName();
        $query = $this->buildCounterQuery($column, '+', $count);

        // 存储查询（插值后的可读SQL），用于调试与 getSqlLogs
        $this->_lastQuery = $this->interpolateQuery($query);
        $this->_queryType = 'update';

        $affected = $this->query($query, false);

        // inc/dec 本质是 UPDATE，广播的 action 统一为 update
        if ($affected !== false && $affected > 0) {
            $this->dispatchChanged($table, 'update', (int)$affected);
        }

        return $affected;
    }

    /**
     * 列值递减更新
     * 
     * @param string $column 列名
     * @param int $count 递减的数值，默认为1
     * @return int|bool 影响的行数或失败时返回false
     */
    public function dec($column, int $count = 1)
    {
        $table = $this->rawTableName();
        $query = $this->buildCounterQuery($column, '-', $count);

        // 存储查询（插值后的可读SQL），用于调试与 getSqlLogs
        $this->_lastQuery = $this->interpolateQuery($query);
        $this->_queryType = 'update';

        $affected = $this->query($query, false);

        if ($affected !== false && $affected > 0) {
            $this->dispatchChanged($table, 'update', (int)$affected);
        }

        return $affected;
    }

    /**
     * 定义子节点查询
     * 
     * @param string $alias 子节点名称，将作为结果集中的键名
     * @param array $columns 子节点要查询的字段，格式为 ['字段别名' => '表.字段名']
     * @return $this
     */
    public function joinNode($alias, $columns)
    {
        // 检查是否有JOIN语句
        if (is_null($this->join)) {
            return $this;
        }

        // 校验节点别名，防止注入
        $alias = $this->validateIdentifier($alias);
        $this->joinNodes[] = $alias;

        // 构建字段列表（注意：循环变量不能用$alias，会覆盖节点别名）
        $fieldList = [];
        foreach ($columns as $colAlias => $field) {
            $fieldList[] = $this->validateIdentifier($field, true) . ' AS ' . $this->validateIdentifier($colAlias);
        }

        // 使用子查询构建嵌套数据
        $subQuery = "(SELECT " . implode(', ', $fieldList) . " FROM " . $this->from . " WHERE " . $this->where . ")";

        // 子查询中的占位符与主WHERE的绑定值相同，但子查询在SQL文本中位于SELECT子句（先于主WHERE出现），
        // 因此需要将当前WHERE对应的绑定参数复制一份前置，保持占位符与绑定顺序一致。
        // 同时记录前置数量：JOIN 绑定在 SQL 文本中位于子查询之后、主 WHERE 之前，
        // buildSelectQuery() 需据此把 $joinBindings 插到「子查询副本」与「主 WHERE」之间
        $wherePlaceholderCount = substr_count((string)$this->where, '?');
        $whereBindings = array_slice($this->bindings, 0, $wherePlaceholderCount);
        $this->bindings = array_merge($whereBindings, $this->bindings);
        $this->subqueryBindingsCount = $wherePlaceholderCount;

        // 将子查询添加到SELECT中
        $this->select("({$subQuery}) AS {$alias}");
        
        // 添加GROUP BY子句
        if (is_null($this->groupBy)) {
            $this->group($this->from . '.id');
        }
                    
        return $this;
    }

    /**
     * 解析查询结果中的子查询数据
     * 递归处理结果集中的子节点数据
     * 
     * @param mixed $results 查询结果
     * @return mixed 处理后的结果
     */
    protected function nodeParser($results)
    {
        if (empty($this->joinNodes)) {
            return $results;
        }
        
        // 使用array_walk_recursive递归处理所有结果
        array_walk_recursive($results, function(&$value, $key) {
            // 处理嵌套对象
            if (is_object($value)) {
                return;
            }
            
            // 如果键名在joinNodes中，处理子查询结果
            if (in_array($key, $this->joinNodes)) {
                // 将子查询结果转换为数组
                if (is_string($value)) {
                    $value = json_decode($value, true);
                }
            }
        });
        
        return $results;
    }

    /**
     * 追加排序
     *
     * 语义是「追加」不是「覆盖」：多次调用按调用顺序拼成多字段排序，
     * 前者是主排序、后者依次降为次排序。要清掉已有排序用 reorder()：
     * reorder() 无参 = 清空全部排序，reorder($columns) = 清空后重新设置。
     *
     * @param string|array $columns 排序字段，支持多字段写法：
     *   - 字符串逗号分隔，每段可带独立方向: 'sort ASC, id DESC'
     *   - 数组形式所有字段共用 $order 方向: ['sort', 'id'], 'DESC'
     * @param string $order 排序方式（段内未显式指定方向时使用）
     * @return $this
     */
    public function order($columns, $order = 'ASC')
    {
        // 排序方向白名单，防止方向位注入
        $order = strtoupper(trim((string)$order));
        if (!in_array($order, ['ASC', 'DESC'], true)) {
            throw new \InvalidArgumentException('非法的排序方向: ' . $order);
        }

        if (is_array($columns)) {
            $sql = implode(', ', array_map(function ($column) use ($order) {
                return $this->validateIdentifier($column, true) . " {$order}";
            }, $columns));
        } else {
            $columns = trim((string)$columns);
            // 处理特殊情况如RAND()
            if (strtolower($columns) === 'rand()') {
                $this->appendOrder($columns);
                return $this;
            }

            // 按顶层逗号拆分多字段（括号内逗号不拆，兼容 FIELD(a,b) 等函数形式）
            $segments = [];
            $current = '';
            $depth = 0;
            $length = strlen($columns);
            for ($i = 0; $i < $length; $i++) {
                $char = $columns[$i];
                if ($char === '(') {
                    $depth++;
                } elseif ($char === ')') {
                    $depth--;
                }
                if ($char === ',' && $depth === 0) {
                    $segments[] = $current;
                    $current = '';
                } else {
                    $current .= $char;
                }
            }
            $segments[] = $current;

            // 每段形如 "field [ASC|DESC]"：先摘尾部方向，剩余整体作为字段
            // （不做空白拆 token，避免 FIELD(a, 'b') 等含空格函数形式被拆碎）
            $parts = [];
            foreach ($segments as $segment) {
                $segment = trim($segment);
                if ($segment === '') {
                    throw new \InvalidArgumentException('非法的排序字段: 空的排序段');
                }
                if (preg_match('/^(.+?)\s+(ASC|DESC)$/i', $segment, $m)) {
                    $field = trim($m[1]);
                    $direction = strtoupper($m[2]);
                } else {
                    // 未显式指定方向，沿用第二参默认方向（入口已过白名单）
                    $field = $segment;
                    $direction = $order;
                }
                $parts[] = $this->validateIdentifier($field, true) . " {$direction}";
            }
            $sql = implode(', ', $parts);
        }

        $this->appendOrder($sql);
        return $this;
    }

    /**
     * 覆盖排序 / 清空排序
     *
     * 与 order() 的区别是「先清空已有排序」，两种用法：
     *   - reorder()                  不传字段：把排序整个清掉（SQL 里不再有 ORDER BY）；
     *   - reorder($columns, $order)  传字段：清掉旧排序后按新字段重新排，
     *                                用于「默认排序 + 按调用方参数整体替换」，
     *                                否则 order() 会把新字段追加在老字段后面，老字段仍主导结果。
     *
     * @param string|array|null $columns 排序字段，写法同 order()；null 表示只清空
     * @param string $order 排序方式
     * @return $this
     */
    public function reorder($columns = null, $order = 'ASC')
    {
        $this->orderBy = null;

        // 无字段：仅清空，不再叠加任何排序
        if ($columns === null) {
            return $this;
        }

        return $this->order($columns, $order);
    }

    /**
     * 把一段排序列追加到当前排序后面（内部用，保证 order()/reorder() 拼接口径一致）
     *
     * @param string $sql 已校验过的排序列片段
     * @return void
     */
    protected function appendOrder($sql)
    {
        if ($sql === '') {
            throw new \InvalidArgumentException('非法的排序字段: 空的排序段');
        }

        $this->orderBy = ($this->orderBy === null || $this->orderBy === '')
            ? $sql
            : $this->orderBy . ', ' . $sql;
    }

    /**
     * 判断字段为NULL
     * 
     * @param string|array $column 字段名
     * @return $this
     */
    public function isNull($column)
    {
        if (is_array($column)) {
            foreach ($column as $col) {
                $this->where($col, 'IS NULL');
            }
        } else {
            $this->where($column, 'IS NULL');
        }
        return $this;
    }

    /**
     * OR条件判断字段为NULL
     * 
     * @param string|array $column 字段名
     * @return $this
     */
    public function orIsNull($column)
    {
        if (is_array($column)) {
            foreach ($column as $col) {
                $this->orWhere($col, 'IS NULL');
            }
        } else {
            $this->orWhere($column, 'IS NULL');
        }
        return $this;
    }

    /**
     * 判断字段不为NULL
     * 
     * @param string|array $column 字段名
     * @return $this
     */
    public function notNull($column)
    {
        if (is_array($column)) {
            foreach ($column as $col) {
                $this->where($col, 'IS NOT NULL');
            }
        } else {
            $this->where($column, 'IS NOT NULL');
        }
        return $this;
    }

    /**
     * OR条件判断字段不为NULL
     * 
     * @param string|array $column 字段名
     * @return $this
     */
    public function orNotNull($column)
    {
        if (is_array($column)) {
            foreach ($column as $col) {
                $this->orWhere($col, 'IS NOT NULL');
            }
        } else {
            $this->orWhere($column, 'IS NOT NULL');
        }
        return $this;
    }
}