# EasySwoole Process

用 PHP 启动子进程，执行一次性任务、运行常驻服务，或给已有的 Swoole Server 添加后台任务。无需安装 EasySwoole 主框架。

**第一次使用？** 先[安装组件](#install)，再用 [hello.php](#hello) 启动第一个子进程。看到父进程回收子进程后，就可以试试每秒打印时间的 [worker.php](#worker)。

| 想做什么 | 从哪里开始 | 运行后会看到什么 |
| --- | --- | --- |
| 执行一次任务 | [hello.php](#hello) | 子进程打印消息后退出 |
| 运行常驻任务 | [worker.php](#worker) | 时钟每秒打印一次，演示约 3 秒后自动停止 |
| 同时启动多个实例 | [clocks.php](#config) | 两个时钟各有自己的 PID |
| 进程异常退出后重试 | [retry.php](#retry) | 父进程记录退出结果，异常时最多重试一次 |
| 给 HTTP 服务添加后台任务 | [server.php](#server) | 刷新页面，看到后台计数器递增 |
| 观察原生 HTTP Worker | [workers.php](#native-worker) | 查询心跳，比较重载前后的 PID 和代次 |
| 观测孙进程 | [grandchild.php](#grandchild) | 主进程读到孙进程的心跳，每个进程各自回收它启动的子进程 |

**按需查阅**　[配置项](#options) · [停止与重启](#supervisor) · [运行信息](#monitor) · [Pipe 与 Socket](#more) · [常见问题](#faq)

<a id="install"></a>

## 1. 安装

以下命令在 Linux 或 macOS 终端中执行。请使用支持创建子进程的 PHP 命令行环境。

| 依赖 | 要求 | 检查命令 |
| --- | --- | --- |
| PHP | 8.2 及以上的 8.x 版本，输出中有 `(cli)` | `php -v` |
| Swoole 扩展 | 6.2.0 及以上，输出中有 `Swoole => enabled` | `php --ri swoole` |
| Composer | 能正常显示版本号 | `composer --version` |

<details>
<summary>还没有安装 Swoole 或 Composer？</summary>

Composer 不会自动安装 PHP 扩展。已有 PHP、PECL 和编译环境时，可以参照 [Swoole 官方安装说明](https://github.com/swoole/swoole-src#install) 安装。

```bash
pecl install swoole
php --ini
```

查看 `Loaded Configuration File` 指向的 CLI 配置文件。如果已加载的配置文件都没有启用 Swoole，在该文件中添加一行。

```ini
extension=swoole.so
```

重新执行 `php --ri swoole` 确认版本。机器上有多套 PHP 时，确保 `pecl` 和终端里的 `php` 对应同一套 PHP。

如果找不到 `composer` 命令，请按 [Composer 官方安装说明](https://getcomposer.org/download/) 安装。

</details>

### 安装 1.0

已有项目请直接进入项目根目录。新建练习项目可以先执行下面两行。

```bash
mkdir process-demo
cd process-demo
```

在项目根目录安装组件。`^1.0` 会选择符合当前环境的最新 1.x 版本。

```bash
composer require 'easyswoole/process:^1.0'
```

**把示例文件放在项目根目录，与 `vendor/` 同级。** 这样可以直接使用示例中的 `vendor/autoload.php` 加载组件。

<details>
<summary>想先确认安装成功？运行这条命令，预期输出 hello/0</summary>

```bash
php -r '
require "vendor/autoload.php";
echo (new EasySwoole\Process\ProcessConfig("hello/0"))->getProcessId(), PHP_EOL;
'
```

如果提示找不到文件或类，请查看[常见问题](#faq)和 [Composer 自动加载说明](https://getcomposer.org/doc/01-basic-usage.md#autoloading)。

</details>

<a id="hello"></a>

## 2. 第一个子进程，打印消息后退出

运行脚本的 PHP 进程叫**父进程**。它启动一个**子进程**来打印消息，然后等待子进程退出。每个进程都有自己的编号，称为 **PID**。

### 新建 `hello.php`

```php
<?php

use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessConfig;
use Swoole\Process;

require __DIR__ . '/vendor/autoload.php';

final class HelloProcess extends AbstractProcess
{
    protected function run(mixed $arg): void
    {
        echo '子进程 ', getmypid(), ' 收到消息：', $arg, PHP_EOL;
    }
}

$config = (new ProcessConfig())->setArg('你好，EasySwoole！');
$worker = new HelloProcess($config);

echo '父进程 ', getmypid(), ' 准备启动任务', PHP_EOL;
$pid = $worker->getSwooleProcess()->start();
if ($pid === false) {
    throw new RuntimeException('子进程启动失败');
}

$exit = Process::wait();
if ($exit !== false) {
    echo '父进程已回收子进程 ', $exit['pid'], PHP_EOL;
}
```

### 运行并核对输出

```bash
php hello.php
```

```text
父进程 42010 准备启动任务
子进程 42011 收到消息：你好，EasySwoole！
父进程已回收子进程 42011
```

你的 PID 会不同。注意示例里的 `42011` 出现了两次，说明父进程回收的正是打印消息的子进程。

1. `setArg()` 设置消息。试着把消息换成自己的名字。
2. `getSwooleProcess()->start()` 启动子进程。子进程自动执行 `run($arg)`。
3. `Process::wait()` 让父进程等待并回收子进程，取得退出结果。

这里直接调用原生 `start()`，没有自动心跳。`run()` 返回后，没有定时器或其他待处理事件，子进程就会自然退出。

<a id="worker"></a>

## 3. 常驻任务，每秒打印一次时间

子进程每秒打印一次时间。约 3 秒后，父进程查询子进程的 PID，再通知它停机。这个例子会用到两个新对象。

| 对象 | 在这个例子中负责什么 |
| --- | --- |
| `ProcessRegistry` 注册器 | 记录要启动的时钟，供父进程查询运行信息 |
| `ProcessSupervisor` 监管器 | 启动时钟、请求停机、回收子进程 |

### 新建 `worker.php`

```php
<?php

use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessSupervisor;
use Swoole\Timer;

require __DIR__ . '/vendor/autoload.php';

final class ClockProcess extends AbstractProcess
{
    private ?int $timerId = null;

    protected function run(mixed $arg): void
    {
        printf("时钟启动，PID %d\n", getmypid());
        $this->timerId = Timer::tick(1000, static function () {
            printf("[%d] %s\n", getmypid(), date('H:i:s'));
        });
    }

    protected function onShutDown(): void
    {
        // 清理业务自己创建的定时器。
        if ($this->timerId !== null) {
            Timer::clear($this->timerId);
        }
        echo '时钟已停止', PHP_EOL;
    }
}

$config = (new ProcessConfig('clock/0'))
    ->setProcessName('demo-clock')
    ->setProcessGroup('clocks');

$registry = new ProcessRegistry();
$registry->addProcess(new ClockProcess($config));

$supervisor = new ProcessSupervisor($registry);
$supervisor->start();

try {
    sleep(3); // 仅让父进程等待，子进程继续运行。
    $info = $registry->getProcessInfo('clock/0');
    if ($info !== null) {
        echo '父进程查到 PID ', $info['pid'], '，第 ', $info['generation'], ' 代', PHP_EOL;
    }
} finally {
    $supervisor->shutdown();
    $supervisor->wait(); // 这个例子只有一个子进程。
}
```

### 运行并核对输出

```bash
php worker.php
```

```text
时钟启动，PID 42020
[42020] 10:30:01
[42020] 10:30:02
父进程查到 PID 42020，第 1 代
时钟已停止
```

时间前的 PID 应与父进程查到的 PID 一致。定时器触发时机不同，可能会多打印一行时间。

**想让时钟一直运行？** 把 `sleep(3);` 换成 `fgets(STDIN);`，在交互式终端里重新运行。按回车后，父进程才会查询并停止时钟。

### 为什么 `run()` 返回后子进程还在运行？

通过注册器启动的自定义进程会在执行 `run()` 前登记并上报第一次心跳，之后每 **100 毫秒**自动上报一次。即使删掉打印时间的定时器，心跳也会让空闲进程继续运行。

- **启动时**　`sleep(3)` 只控制演示时长。任务是否准备就绪，需要业务自己判断。
- **停机时**　组件撤销心跳和 Pipe 监听。你创建的定时器、连接和协程需要自己清理。
- **清理时**　`onShutDown()` 可能在初始化完成前触发，也不保证有协程环境。强杀时可能没有机会执行清理。

<a id="config"></a>

## 4. 用同一个类启动多个进程

每个实例都要新建一份 `ProcessConfig`。用 `processId` 给任务编号，这个编号也叫 Key，在同一个注册器中必须唯一。以两个时钟为例，`clock/0` 和 `clock/1` 可以共用 `ClockProcess` 类和 `clocks` 分组。

| 标识 | 示例 | 重启时会怎样 |
| --- | --- | --- |
| `processId`（Key） | `clock/0` | 沿用同一个任务编号 |
| `pid` | `42020` | 操作系统重新分配，通常会变，也可能被复用 |
| `generation`（代次） | `1` → `2` | 同一注册器中，同一个 Key 每成功登记一次就加一 |

### 运行两个时钟

复制 [worker.php](#worker) 并命名为 `clocks.php`。保留文件开头和 `ClockProcess` 类，替换从 `$config =` 到文件末尾的内容。

<details>
<summary>展开 clocks.php 的替换代码</summary>

```php
$registry = new ProcessRegistry();

for ($i = 0; $i < 2; ++$i) {
    $config = (new ProcessConfig("clock/{$i}"))
        ->setProcessName("demo-clock-{$i}")
        ->setProcessGroup('clocks');
    $registry->addProcess(new ClockProcess($config));
}

$supervisor = new ProcessSupervisor($registry);
$supervisor->start();

try {
    sleep(3);
    foreach ($registry->getProcessInfoList() as $info) {
        echo $info['processId'], ' 的 PID 是 ', $info['pid'], PHP_EOL;
    }
} finally {
    $supervisor->shutdown();
    while ($supervisor->hasChildren()) {
        if (!$supervisor->wait()) {
            throw new RuntimeException('等待子进程退出时被中断');
        }
    }
}
```

</details>

```bash
php clocks.php
```

你会看到 `clock/0` 和 `clock/1` 各自的 PID。每次 `wait()` 最多回收一个受管子进程，所以这里用循环等待两个进程都退出。

<a id="options"></a>

### 配置项速查

| 配置 | 何时需要 | 说明 |
| --- | --- | --- |
| `new ProcessConfig('clock/0')` | 建议指定 Key | 最多 63 字节。省略时自动生成，用 `getProcessId()` 读取 |
| `setProcessName('demo-clock')` | 注册前必填 | 最多 256 字节，用于展示和设置进程标题，可重复 |
| `setProcessGroup('clocks')` | 注册前必填 | 最多 128 字节，用于归类 |
| `setArg($value)` | 传递启动参数 | 默认 `null`，在 `run($arg)` 中接收 |
| `setEnableCoroutine(true)` | 控制协程环境 | 默认开启。TCP 和 Unix Socket 服务必须保持开启。需要串行处理连接时，用 `setAsyncCallback(false)` |
| `setPipeType(...)` | 进程间通信 | 默认关闭，见 [Pipe 用法](#more) |

**先配好，再注册或取句柄。** 一旦 `addProcess()` 或 `getSwooleProcess()` 成功，就不要再修改任何配置，包括名称、分组、启动参数和 Socket 选项。组件不会冻结配置，也不保证修改后的行为。

注册时，名称和分组不能只包含空白字符。挂载到 Server 或启动监管器后，注册器不再接受新的自定义进程。

父子进程各有一份普通 PHP 变量。子进程修改 `$arg` 里的普通数组，父进程看不到变化。要共享计数器，可以用 [Swoole Atomic](#server)。

<a id="supervisor"></a>

## 5. 独立运行时如何停止、重启与回收进程

用 `ProcessSupervisor` 管理独立运行的子进程。已有 Swoole Server 的项目可以直接看[第 6 节](#server)。

> **启动和重启都需要满足 Swoole 的 fork 条件。** 请用专门的命令行脚本作为父进程，在协程外启动和回收子进程。`wait()` 也可能触发重启，因此父进程在管理期间应避免启用会阻止 fork 的 Swoole 异步线程。监管器不检查这些条件，违规调用可能导致父进程直接退出。子进程仍可使用协程。

### 选择启动方式

| 父进程接下来要做什么 | 启动方式 |
| --- | --- |
| 一直等到所有子进程退出 | `$supervisor->run()`，内部会启动并循环回收 |
| 查询状态、发送命令或处理信号 | `$supervisor->start()`，之后自行调用 `wait()` 或 `wait(false)` |

两种方式选一种。由监管器负责回收时，请勿混用原生 `Process::wait()`。

### 管理已启动的进程

下面的方法都由父进程在 `$supervisor` 上调用。`clock/0` 是注册时指定的 Key。

| 目的 | 方法 | 结果 |
| --- | --- | --- |
| 正常停止 | `stop('clock/0')` | 发送 SIGTERM，请求清理退出，回收后不再拉起 |
| 重启 | `restart('clock/0')` | 请求旧进程退出，等 `wait()` 回收后再启动 |
| 恢复已停止的任务 | `startProcess('clock/0')` | 任务必须已注册，且没有待回收的子进程。返回新 PID |
| 强制停止 | `kill('clock/0')` | 发送 SIGKILL，业务可能来不及清理 |
| 全部停止 | `shutdown()` | 取消重启，请求全部子进程停止 |
| 查看是否还需回收 | `hasChildren()` | 包括仍在运行和已退出但尚未回收的子进程 |
| 等待退出 | `wait()` | 阻塞等待，处理一个受管子进程的退出后返回 `true` |
| 立即检查 | `wait(false)` | 返回 `false` 表示这次没有回收子进程，子进程可能仍在运行 |

**发出停止请求后，记得回收。** `stop()`、`restart()`、`kill()` 返回 `true` 表示请求已受理。没有对应的受管进程时返回 `false`。调用 `shutdown()` 后也要继续 `wait()`，直到 `hasChildren()` 返回 `false`。

<a id="retry"></a>

### 进程异常退出，最多重试一次

默认情况下，监管器不会自动重启意外退出的进程。可以通过 `onProcessExit()` 决定是否重试。

复制 [worker.php](#worker) 并命名为 `retry.php`。保留 `$supervisor = new ProcessSupervisor($registry);` 及之前的代码，替换这一行之后的全部内容。

<details>
<summary>展开 retry.php 的替换代码</summary>

```php
$retried = false;

$supervisor->onProcessExit(
    static function (AbstractProcess $process, int $pid, int $code, int $signal) use (&$retried): bool {
        $key = $process->getConfig()->getProcessId();
        echo "{$key} 已退出，PID={$pid}，退出码={$code}，信号={$signal}", PHP_EOL;

        if ($retried || ($code === 0 && $signal === 0)) {
            return false;
        }
        $retried = true;
        return true;
    }
);

$supervisor->start();
try {
    $until = time() + 10;
    while ($supervisor->hasChildren() && time() < $until) {
        $supervisor->wait(false);
        usleep(50_000); // 两次检查之间休息 50 毫秒，避免空转。
    }
} finally {
    $supervisor->shutdown();
    while ($supervisor->hasChildren()) {
        if (!$supervisor->wait()) {
            throw new RuntimeException('等待子进程退出时被中断');
        }
    }
}
```

</details>

```bash
php retry.php
```

- **正常运行**　约 10 秒后父进程请求停机，打印退出信息。
- **模拟失败**　在 `ClockProcess::run()` 方法体开头临时加上 `throw new RuntimeException('模拟任务失败');` 并重新运行。你会看到异常日志，同一个 Key 先后对应两个 PID。第二次失败后父进程结束。试完请删除这一行。

| 回调 | 谁来执行 | 适合做什么 |
| --- | --- | --- |
| `onShutDown()` | 子进程 | 清理定时器、连接等业务资源 |
| `onProcessExit()` | 父进程回收子进程后 | 记录退出码和信号，返回 `true` 请求重试。子进程来不及登记或清理时也能收到退出结果 |

主动停止、强杀或整体关闭后，即使回调返回 `true` 也不会重启。不要在回调中再次调用 `wait()` 或手动启动同一个 Key。

示例中的 `$retried` 只管理一个任务。多个任务可按 Key 分别计数。需要延迟重试时，由父进程调度，避免长时间阻塞退出回调。

更多示例见[手动停止与恢复](design.md#example-j)和[关闭超时后强制停止](design.md#example-k)。

<a id="server"></a>

## 6. 给 Swoole Server 添加后台任务

让后台进程 `counter/0` 每秒给共享计数器加一，HTTP Worker 负责读取并返回结果。这个例子可以单独运行。

**接入已有服务时**，在 `$server->start()` 之前调用 `$registry->attachToServer($server)`。Swoole 负责启动和回收这些进程，同一批进程不要再交给 `ProcessSupervisor`。

### 新建 `server.php`

<details>
<summary>展开 server.php 完整代码（后台计数器和 HTTP 服务）</summary>

```php
<?php

use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;
use Swoole\Atomic;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;
use Swoole\Timer;

require __DIR__ . '/vendor/autoload.php';

final class CounterProcess extends AbstractProcess
{
    private ?int $timerId = null;

    protected function run(mixed $arg): void
    {
        $this->timerId = Timer::tick(1000, static function () use ($arg) {
            $arg->add();
        });
    }

    protected function onShutDown(): void
    {
        if ($this->timerId !== null) {
            Timer::clear($this->timerId);
        }
    }
}

// 必须在启动 Server 之前创建，两个进程才能访问同一份共享数据。
$counter = new Atomic(0);
$registry = new ProcessRegistry();
$config = (new ProcessConfig('counter/0'))
    ->setProcessName('demo-counter')
    ->setProcessGroup('counters')
    ->setArg($counter);
$registry->addProcess(new CounterProcess($config));

$server = new Server('127.0.0.1', 9501, SWOOLE_PROCESS);
$server->set(['worker_num' => 1]);
$server->on('Request', static function (Request $request, Response $response) use ($registry, $counter) {
    $info = $registry->getProcessInfo('counter/0');
    $response->header('Content-Type', 'application/json');
    $response->end(json_encode([
        'count' => $counter->get(),
        'pid' => $info['pid'] ?? null,
        'generation' => $info['generation'] ?? null,
    ]));
});

$registry->attachToServer($server);
$server->start();
```

</details>

### 启动服务并查看计数

**终端 1** 启动服务，保持窗口打开。

```bash
php server.php
```

**终端 2** 执行下面的命令，也可以用浏览器打开同一地址。

```bash
curl http://127.0.0.1:9501/
```

```json
{"count":3,"pid":42012,"generation":1}
```

隔几秒再访问，`count` 应该变大。演示结束后，在终端 1 按 `Ctrl+C` 停止服务。

- **第一次查询到 `null`**　可能是后台进程还没登记。`attachToServer()` 只提交进程定义，启动顺序没有保证，稍后再查 `pid` 和 `generation`。
- **端口被占用**　同时修改代码和访问地址中的 `9501`。

<a id="monitor"></a>

## 7. 查询进程信息与心跳

在 [worker.php](#worker) 的 `sleep(3);` 后面加上这一行，就能看到所有已登记进程的运行信息。

```php
print_r($registry->getProcessInfoList());
```

查询时要使用**启动前创建的同一个注册器**。在另一个终端重新 `new ProcessRegistry()` 会得到独立的数据。

### 查询方法速查

| 想查什么 | 调用方法 |
| --- | --- |
| 一个进程的运行信息 | `$registry->getProcessInfo('clock/0')` |
| 全部运行信息，包括主动登记的原生 Worker | `$registry->getProcessInfoList()` |
| 一个自定义进程对象，例如给它发消息 | `$registry->getProcess('clock/0')` |
| 已注册的全部自定义进程对象 | `$registry->getProcessList()` |

`addProcess()` 保存进程定义。子进程启动并成功登记后才有运行信息。查不到时，单条查询返回 `null`，列表查询返回 `[]`。

### 怎么判断卡顿或频繁重启？

连续查询同一个 Key，对比两次结果。

- **心跳是否正常**　看 `lastHeartbeatAt` 是否持续更新。两次心跳相隔 350 毫秒，扣除正常间隔 100 毫秒，本次延迟约 250 毫秒。第一次心跳的延迟为 `null`。
- **是否频繁重启**　看 `generation` 是否不断递增，`registeredAt` 是否反复变化。
- **进程是否退出**　`shutdownAt` 表示进程主动停报的时间。强杀可能留下旧记录，仅凭 PID 或空的 `shutdownAt` 无法判断进程是否还活着。

<details>
<summary>展开运行信息字段表，查看时间和内存单位</summary>

| 字段 | 含义 |
| --- | --- |
| `processId`、`processName`、`processGroup` | 任务 Key、名称和分组 |
| `pid`、`parentPid`、`generation` | 进程 PID、父进程 PID 和代次 |
| `registeredAt`、`lastHeartbeatAt`、`shutdownAt` | 登记、最近一次心跳、停报的时间 |
| `lastHeartbeatDelayMs`、`maxHeartbeatDelayMs` | 最近一次延迟、最大延迟，单位为毫秒 |
| `maxHeartbeatDelayAt` | 首次出现最大延迟的时间 |
| `memoryUsage`、`memoryPeakUsage` | PHP 内存管理器当前保留的内存和峰值，单位为字节 |

两个内存值都包含 PHP 留作复用的空闲空间。释放变量后，`memoryUsage` 可能暂时不变。它和系统工具显示的进程常驻内存（RSS）统计范围不同。

受管自定义进程每次启动时都会在登记前调用一次 `memory_reset_peak_usage()`，从当前用量开始统计，避免带入父进程的历史峰值。原生 Worker、业务创建的孙进程和未绑定注册器的进程可自行选择统计起点。后续手动重置也会改变上报的峰值。

时间字段都是 Unix 毫秒时间戳。用 `date('H:i:s', intdiv($info['registeredAt'], 1000))` 可以把登记时间转成时分秒。

</details>

<a id="native-worker"></a>

## 8. 观测原生 HTTP Worker

[第 6 节](#server)的后台计数器会自动上报心跳。要同时看到处理 HTTP 请求的原生 Worker，需要让每个 Worker 自己登记、上报和停报。

| 时机 | 自定义进程 | 原生 HTTP Worker |
| --- | --- | --- |
| 启动 | 用 `addProcess()` 注册，启动后自动登记 | Swoole 按 `worker_num` 创建，每个 Worker 在 `WorkerStart` 中调用一次 `registerCurrent()` |
| 运行 | 组件自动上报 | 用返回的 `ProcessReporter` 立即上报一次，之后每 100 毫秒调用 `heartBeat()` |
| 退出 | 组件自动清理 | 在 `WorkerExit` 和 `WorkerStop` 中清除定时器并调用 `shutdown()` |

两种进程都可以通过 `$registry->getProcessInfoList()` 查询。只有原生 Worker 时，无需调用 `addProcess()` 或 `attachToServer()`。

### 第一步，启动两个 HTTP Worker

在项目根目录新建 `workers.php`。这个示例使用本机端口 `9502`，可以独立运行。

<details>
<summary>展开 workers.php 完整代码（登记、心跳、退出清理和 HTTP 查询）</summary>

```php
<?php

use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessReporter;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;
use Swoole\Timer;

require __DIR__ . '/vendor/autoload.php';

// 在启动前创建一次，让所有 Worker 共享同一张进程表。
$registry = new ProcessRegistry();
$server = new Server('127.0.0.1', 9502, SWOOLE_PROCESS);
$server->set([
    'worker_num' => 2,
    'reload_async' => true,
]);

$server->on('Start', static function (Server $server) {
    printf("重载本次演示的 Worker 请执行 kill -USR1 %d\n", $server->master_pid);
});

// 每个 Worker 进程各自保存这两个变量，供启动和退出回调共同使用。
$reporter = null;
$timerId = null;

$startReporting = static function (Server $server, int $workerId) use ($registry, &$reporter, &$timerId) {
    // 可选。本例从 Worker 启动时统计内存峰值。
    memory_reset_peak_usage();
    $key = "worker/{$workerId}";
    $reporter = $registry->registerCurrent($key, "http-{$workerId}", 'http');

    // 先报第一拍，不必等第一个定时周期。
    if ($reporter->heartBeat()) {
        $id = Timer::tick(
            ProcessReporter::HEARTBEAT_INTERVAL_MS,
            static function (int $id) use ($reporter, &$timerId) {
                if (!$reporter->heartBeat()) {
                    Timer::clear($id);
                    $timerId = null;
                }
            }
        );
        if ($id === false) {
            throw new RuntimeException("无法为 {$key} 创建心跳定时器");
        }
        $timerId = $id;
    }

    printf("%s 启动，PID %d，第 %d 代\n", $key, getmypid(), $reporter->getGeneration());
};

// 退出时先撤销自己的定时器，再通知注册器停止上报。
$stopReporting = static function () use (&$reporter, &$timerId) {
    if ($timerId !== null) {
        Timer::clear($timerId);
        $timerId = null;
    }
    if ($reporter !== null) {
        $reporter->shutdown();
        printf("PID %d 停止上报\n", getmypid());
        $reporter = null;
    }
};

$server->on('WorkerStart', $startReporting);
$server->on('WorkerExit', $stopReporting);
$server->on('WorkerStop', $stopReporting);

$server->on('Request', static function (Request $request, Response $response) use ($registry) {
    $workers = $registry->getProcessInfoList();
    ksort($workers);
    $response->header('Content-Type', 'application/json; charset=utf-8');
    $response->end(json_encode($workers, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
});

$server->start();
```

</details>

在**终端 1** 启动服务，等两个 Worker 都打印启动信息。保留这个窗口，稍后会用到它打印的重载命令。

```bash
php workers.php
```

### 第二步，确认两个 Worker 都在上报

在**终端 2** 运行下面的命令，隔几秒再运行一次。

```bash
curl http://127.0.0.1:9502/
```

应当能看到 `worker/0` 和 `worker/1` 两条记录，且两者的 `lastHeartbeatAt` 都在变大。一次请求只由其中一个 Worker 处理，但它可以从共享表中读到另一个 Worker 的心跳。

<details>
<summary>展开两条 Worker 记录的 JSON 示例（部分字段）</summary>

```json
{
    "worker/0": {
        "pid": 98424,
        "generation": 1,
        "lastHeartbeatAt": 1798190317770,
        "lastHeartbeatDelayMs": 0,
        "memoryUsage": 6291456,
        "memoryPeakUsage": 8388608,
        "shutdownAt": null
    },
    "worker/1": {
        "pid": 98425,
        "generation": 1,
        "lastHeartbeatAt": 1798190317770,
        "lastHeartbeatDelayMs": 1,
        "memoryUsage": 6291456,
        "memoryPeakUsage": 6291456,
        "shutdownAt": null
    }
}
```

</details>

只想查第一个 Worker 时，在请求回调中调用 `$registry->getProcessInfo('worker/0')` 即可。字段含义见[运行信息](#monitor)。

### 第三步，重载并比较 PID 和代次

1. 从终端 1 的启动日志中复制完整的 `kill -USR1` 命令，在终端 2 执行。请使用**本次演示的 Master PID**，不要用查询结果中的 Worker PID。
2. 等终端 1 显示两个新 Worker 启动，再执行一次 `curl http://127.0.0.1:9502/`。
3. 对比前后的结果。下面是一次本地演示的数据，你的 PID 会不同。

| Key | 重载前 PID | 重载后 PID | 代次 |
| --- | ---: | ---: | --- |
| `worker/0` | 98424 | 98431 | 1 → 2 |
| `worker/1` | 98425 | 98432 | 1 → 2 |

**重载后仍然只有两条记录。** Key 使用稳定的 Worker 编号，每次成功登记都会增加代次。如果把 PID 拼进 Key，每次重载都会留下新的记录。

异步重载时，新旧 Worker 可能短暂共存。旧 Worker 发现代次已变，`heartBeat()` 会返回 `false`。此时只清除旧定时器，让手上的请求继续执行，不要重新登记。

演示结束后，在终端 1 按 `Ctrl+C` 停止服务。

### 和后台计数器一起观测

如果你已经跑通了[第 6 节](#server)，可以直接修改 `server.php`，复用它的 `$registry` 和 `$server`。

1. 在文件顶部加上 `use EasySwoole\Process\ProcessReporter;`。
2. 从 `workers.php` 复制 `$reporter = null;` 到 `$server->on('WorkerStop', $stopReporting);` 之间的代码，包含首尾两行。粘贴到 `server.php` 的 `$server->set(...)` 之后，保留原来的 `$registry->attachToServer($server);`。
3. 在 `Request` 回调返回的数组里，紧跟 `'count' => $counter->get(),` 加一行 `'processes' => $registry->getProcessInfoList(),`。

重新运行 `php server.php`，访问 `http://127.0.0.1:9501/`。查看返回结果中的 `processes`。

| `worker_num` | 应该看到的 Key |
| --- | --- |
| `1`（第 6 节的配置） | `counter/0`、`worker/0` |
| 改成 `2` 并重启服务 | `counter/0`、`worker/0`、`worker/1` |

### 接入已有项目时注意什么？

- **复用注册器**　在 `$server->start()` 前创建注册器并绑定事件。已有同名事件回调时，把逻辑合并进去。
- **只登记一次**　`registerCurrent()` 依次接收唯一 Key、展示名称、分组。在 `WorkerStart` 中调用，避免在请求或定时器中反复登记。
- **各自管理心跳**　`heartBeat()` 自动采集时间和内存，并核对 PID 和代次。每个 Worker 有自己的 `$reporter` 和 `$timerId`。`&` 让同一进程内的启动和退出回调共用这两个变量。
- **退出时停报**　两个退出事件共用清理函数，重复触发也只清理一次。`$reporter->shutdown()` 只负责停报，仍属于当前代时才写入 `shutdownAt`。强杀时可能没有退出回调。
- **异常由宿主处理**　原生 Worker 登记或上报失败时，不会调用 `AbstractProcess::onException()`。

> 查询接口仅用于本机演示。返回值包含 PID 和内存等内部信息，线上请限制管理接口的访问权限。

更多细节见[共用注册器](design.md#example-c)和[新旧 Worker 同时上报时的数据归属](design.md#single-table)。

<a id="grandchild"></a>

### 高级用例 · 孙进程独立登记和上报心跳

主进程启动 `task/0`，再由 `task/0` 创建一个短任务 `task/0/job/0`。主进程可以同时查看两者的心跳。**谁启动子进程，谁负责回收它。**

```text
主进程（创建 Registry 和 Supervisor）
└── task/0（组件自动登记和上报）
    └── task/0/job/0（自行登记和上报，约 1 秒后退出）
```

在项目根目录新建 `grandchild.php`。此例只创建一张共享表，通过 `setArg()` 把 Registry 交给中间进程。中间进程需要在协程外 fork，因此用普通的 `AbstractProcess` 并设置 `setEnableCoroutine(false)`。

<details>
<summary>展开 grandchild.php 完整代码</summary>

```php
<?php

use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessReporter;
use EasySwoole\Process\ProcessSupervisor;
use Swoole\Event;
use Swoole\Process;
use Swoole\Timer;

require __DIR__ . '/vendor/autoload.php';

final class TaskProcess extends AbstractProcess
{
    protected function run(mixed $arg): void
    {
        $registry = $arg;
        $job = new Process(static function () use ($registry): void {
            // 孙进程从自己的入口开始统计峰值，用独立的 Key 取得自己的 Reporter。
            memory_reset_peak_usage();
            $reporter = $registry->registerCurrent('task/0/job/0', 'demo-job', 'jobs');

            try {
                if (!$reporter->heartBeat()) {
                    return;
                }

                // 首拍后再报 10 次，模拟一个持续约 1 秒的任务。
                $timer = Timer::tick(
                    ProcessReporter::HEARTBEAT_INTERVAL_MS,
                    static function (int $id) use ($reporter): void {
                        static $ticks = 0;
                        if (!$reporter->heartBeat() || ++$ticks === 10) {
                            Timer::clear($id);
                        }
                    }
                );
                if ($timer === false) {
                    throw new RuntimeException('孙进程心跳定时器创建失败');
                }
                Event::wait();
            } finally {
                $reporter->shutdown();
            }
        }, false, 0, false);

        if ($job->start() === false) {
            throw new RuntimeException('孙进程启动失败');
        }

        // 非阻塞回收，等待期间 task/0 自己的心跳仍可运行。
        Timer::tick(50, static function (int $id): void {
            $exit = Process::wait(false);
            if ($exit !== false) {
                Timer::clear($id);
                printf("task/0 已回收孙进程 %d\n", $exit['pid']);
                Process::kill(getmypid(), SIGTERM);
            }
        });
    }
}

$registry = new ProcessRegistry();
$config = (new ProcessConfig('task/0'))
    ->setProcessName('demo-task')
    ->setProcessGroup('tasks')
    ->setEnableCoroutine(false)
    ->setArg($registry);

$registry->addProcess(new TaskProcess($config));
$supervisor = new ProcessSupervisor($registry);
$supervisor->start();

while (!$supervisor->wait(false)) {
    $job = $registry->getProcessInfo('task/0/job/0');
    if (isset($job['lastHeartbeatAt'])) {
        printf("孙进程 %d，最后心跳 %d\n", $job['pid'], $job['lastHeartbeatAt']);
    }
    usleep(200_000);
}

// 主进程已回收 task/0，仍可以查询两条记录。
foreach ($registry->getProcessInfoList() as $row) {
    printf("%s  PID=%d  父 PID=%s  停报时间=%s\n",
        $row['processId'], $row['pid'], $row['parentPid'] ?? '未知', $row['shutdownAt'] ?? '未停报'
    );
}
```

</details>

```bash
php grandchild.php
```

下面是一次运行的部分输出。观察同一个孙进程的心跳时间是否持续增加。

```text
孙进程 14840，最后心跳 1798199233502
孙进程 14840，最后心跳 1798199233802
task/0 已回收孙进程 14840
task/0/job/0  PID=14840  父 PID=14839  停报时间=1798199234400
task/0  PID=14839  父 PID=14838  停报时间=1798199234451
```

脚本自动退出前会打印两条记录，顺序可能不同。这里孙进程的父 PID `14839` 对应 `task/0`，记录的是登记时的值。没有 `posix_getppid()` 时示例显示“未知”。

- **共享观测**　孙进程沿用主进程创建的 Registry。另建 Registry 会得到一张新表。继承的父进程 Reporter 也不能代替孙进程上报。
- **分别管理**　`registerCurrent()` 只登记运行信息。主进程的 Supervisor 只管理 `task/0`，孙进程由 `task/0` 回收。示例演示正常完成，实际业务还要在中间进程提前停机时安排孙进程退出和回收。
- **独立 Key**　多个并行任务要分配不同的 Key。同一个任务位置重新拉起时可沿用原 Key，登记后代次递增。

<a id="more"></a>

## 9. 进程通信与 Socket 服务

### 通过 Pipe 给子进程发消息

Pipe 是进程间传递消息的管道，默认关闭。要在收到消息时触发回调，请在注册或首次获取原生进程句柄前选好管道类型并开启监听。

```php
$config->setPipeType(\EasySwoole\Process\PipeType::DGRAM)
    ->setEnablePipeEvent(true);
```

1. **发送端**通过已有的进程句柄调用 `write()` 发送消息。
2. **接收端**在子类中实现 `protected function onPipeReadable(\Swoole\Process $process): void`，调用 `$process->read()` 读取消息。一直不读可能反复触发可读事件。

`DGRAM` 适合按条发送短消息。`STREAM` 是连续字节流，需要自己划分消息边界。开启 `setRedirectStdinStdout(true)` 时须选择 `STREAM` 并关闭可读监听。组合错误会在 `addProcess()` 时报告。如果先调用 `getSwooleProcess()`，则在取句柄时报告。异常会指出 Key、进程类名和原因。

参见 [Worker 向自定义进程发送消息](design.md#example-h)。

### 创建 TCP 或 Unix Socket 服务

| 场景 | 继承的类 | 传入的配置 |
| --- | --- | --- |
| 监听本机 TCP 端口 | `AbstractTcpProcess` | `new TcpProcessConfig('127.0.0.1', 9502)` |
| 通过本机文件路径通信 | `AbstractUnixProcess` | `new UnixProcessConfig('/tmp/my-app.sock')` |

这些类位于 `EasySwoole\Process\Socket`。设置名称和分组后，注册、挂载与普通进程相同。

- **启动监听**　通常只需实现 `onAccept()`。如果重写 `run($arg)`，记得调用 `parent::run($arg)`。它在建立监听并执行 `onListenReady()` 后返回。等你的 `run()` 正常返回，组件才开始接收连接。不要在里面等待第一条连接。
- **处理连接**　业务负责关闭客户端。`onAccept()` 抛错时，如果 `onException()` 处理完正常返回，服务会继续接收其他连接。默认的 `onException()` 会重新抛出异常。
- **控制并发**　默认每个连接使用独立协程，`setAsyncCallback(false)` 可改为串行处理。
- **关闭监听**　只想停止接收新连接时，调用 `$this->closeSocketServer()`。它不会停止进程或关闭已接收的连接。初始化或接收循环出错后，如果你在 `onException()` 中处理了异常，请自行决定是否关闭监听。重写 `onShutDown()` 时记得调用 `parent::onShutDown()`。Unix Socket 路径应由当前服务独占。

如果需要在绑定前设置 Socket 选项，可以重写 `createSocket()`，调用 `parent::createSocket()` 取得原生 Socket，设置后返回它。要定制接收循环或在每次连接处理前后增加逻辑，参见 [Socket 扩展方法](design.md#socket-lifecycle)和 [Socket 配置示例](design.md#example-g)。

<a id="faq"></a>

## 10. 常见问题

### Composer 提示缺少 `ext-swoole`，但网站能用 Swoole？

在终端执行 `php --ini` 和 `php --ri swoole`。网站与命令行可能使用不同的 PHP 版本或配置文件。让命令行加载所需扩展后，再执行 Composer 安装。

### 找不到 `vendor/autoload.php` 或组件里的类？

确认已[安装组件](#install)，且示例文件与 `vendor/` 在同一级目录。若把脚本放进 `scripts/`，加载路径要改为 `dirname(__DIR__) . '/vendor/autoload.php'`。

### 为什么 `run()` 返回后进程还不退出？

通过注册器启动的进程会自动心跳。一次性任务可以照[第 2 节](#hello)直接启动。常驻任务请由父进程[发起停止并回收](#supervisor)。如果已经触发 `onShutDown()`，检查业务定时器、监听和协程是否还在运行。

### 为什么心跳停了，或者停止请求迟迟没有响应？

长时间占用执行线程会推迟心跳和信号处理。检查是否存在死循环或阻塞调用。在协程中等待时可以用 `Swoole\Coroutine::sleep()` 让出执行权。示例里的 `sleep(3)` 只用在独立的父进程中。

### 为什么进程抛出异常后退出了？

自定义进程会先把原始异常交给 `onException(Throwable $throwable)`。默认实现向上抛出，组件会为未处理的异常补充进程身份。遇到 `EasySwoole\Process\Exception\ProcessException` 时，可用 `$exception->getPrevious()` 查看被包装的异常。

如果希望消费者跳过一条失败的任务继续工作，请在**处理单条任务的循环内部**捕获异常。仅在 `onException()` 中记录日志并返回，已经退出的业务循环不会继续执行。

### 为什么提示重复注册或注册已关闭？

同一个类可以注册多次，每次都要创建新实例并使用独立的 Key。所有 `addProcess()` 调用都应放在 `attachToServer()` 或监管器启动之前。独立运行时，重启已有任务用 `restart()`，恢复已回收的任务用 `startProcess()`。

## 进一步阅读

- [接口与调用示例](design.md#code-definition) · [进程生命周期与异常处理](design.md#process-errors)
- [设计原则与运行约定](rfc.md) · [异步重载时的心跳归属](design.md#single-table)
- [Apache License 2.0](LICENSE)
