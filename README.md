# EasySwoole Process

用 PHP 启动独立的子进程，处理队列、定时任务或自定义 Socket 服务。可以单独运行，也可以把进程交给已有的 Swoole Server 管理。无需安装 EasySwoole 主框架。

第一次使用，按顺序完成 **[安装](#install) → [运行第一个子进程](#hello) → [启动和停止常驻任务](#worker)**。前两个示例都能自行结束。

| 我想做什么 | 从这里开始 |
| --- | --- |
| 跑完一次任务就退出 | [hello.php](#hello) |
| 让任务一直运行，或者启动多个同类进程 | [worker.php](#worker) · [多进程配置](#config) |
| 停止、重启进程，决定崩溃后是否重新拉起 | [独立监管](#supervisor) |
| 给 Swoole HTTP 服务添加后台任务 | [server.php](#server) |
| 查看 PID、内存、心跳延迟，接入原生 Worker | [运行信息](#monitor) |
| 使用 Pipe 通信、TCP 或 Unix Socket | [进阶用法](#more) |
| 排查安装失败、进程不退出或没有心跳 | [常见问题](#faq) |

<a id="install"></a>

## 1. 安装

准备一个支持创建子进程的命令行环境。以下命令以 Linux 或 macOS 终端为例。所有示例都用 `php 文件名.php` 启动。

### 检查环境

| 依赖 | 要求 | 在终端执行 |
| --- | --- | --- |
| PHP CLI | PHP 8.2 及以上的 8.x 版本 | `php -v` |
| Swoole 扩展 | 6.2.0 或更高版本 | `php --ri swoole` |
| Composer | 用于安装 PHP 包 | `composer --version` |

`php -v` 应显示 `(cli)`，`php --ri swoole` 的输出中应有 `Swoole => enabled` 和版本号。

<details>
<summary>还没有安装 Swoole 或 Composer？</summary>

已有 PHP、PECL 和编译环境时，可以参照 [Swoole 官方安装说明](https://github.com/swoole/swoole-src#install) 安装扩展。

```bash
pecl install swoole
php --ini
```

查看 `Loaded Configuration File` 指向的 CLI 配置文件。如果安装程序没有自动启用扩展，且其他已加载的配置文件里也没有启用它，在该文件中添加一行。

```ini
extension=swoole.so
```

重新执行 `php --ri swoole` 确认版本。机器上有多套 PHP 时，确保 `pecl` 和终端里的 `php` 对应同一套 PHP。

如果找不到 `composer` 命令，请按 [Composer 官方安装说明](https://getcomposer.org/download/) 安装。安装本包不会自动安装 PHP 扩展。

</details>

### 把组件装进项目

**1.0 正式版发布后**，在项目根目录用 Composer 安装。新建练习项目可以从第一行开始，已有项目只需执行最后一行。发布前试用请直接展开下方的源码安装步骤。

```bash
mkdir process-demo
cd process-demo
composer require 'easyswoole/process:^1.0'
```

<details>
<summary>1.0 尚未发布，或想直接试用仓库源码？</summary>

在放置项目的目录中克隆仓库，安装当前分支的依赖。已经克隆仓库的用户在仓库根目录执行最后一行即可。

```bash
git clone https://github.com/easy-swoole/process.git
cd process
composer install --no-dev
```

在组件仓库里无需再次 `composer require easyswoole/process`。源码分支可能包含正式版之后的改动。

</details>

两种方式任选一种。后面的 PHP 文件都放在 **`vendor/` 的同级目录**。代码开头的 `require __DIR__ . '/vendor/autoload.php';` 会加载 [Composer 生成的自动加载文件](https://getcomposer.org/doc/01-basic-usage.md#autoloading)。

开始写代码前，在当前目录运行下面的命令。如果输出 `hello/0`，说明 PHP 已经能找到本组件。

```bash
php -r 'require "vendor/autoload.php"; echo (new EasySwoole\Process\ProcessConfig("hello/0"))->getProcessId(), PHP_EOL;'
```

<a id="hello"></a>

## 2. 第一个子进程，打印消息后退出

终端里执行脚本的 PHP 进程叫**父进程**。它启动另一个 PHP 进程执行任务，这个新进程就是**子进程**。每个运行中的进程都有自己的编号，称为 PID。

新建 `hello.php`，复制以下完整代码。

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

保存后，在同一目录运行以下命令。

```bash
php hello.php
```

正常情况下会看到三行输出，随后回到命令行。你看到的 PID 会不同。

```text
父进程 42010 准备启动任务
子进程 42011 收到消息：你好，EasySwoole！
父进程已回收子进程 42011
```

- `setArg()` 把启动参数传给子进程的 `run($arg)`。试试把消息改成自己的名字再运行一次。
- `getSwooleProcess()` 取得原生进程对象，调用 `start()` 才会启动它。无需自己调用 `run()`。
- `Process::wait()` 在父进程中等待并回收子进程，取得退出结果。

这个例子直接启动进程，没有自动心跳。`run()` 返回后也没有定时器或其他待处理事件，子进程就自然结束了。

<a id="worker"></a>

## 3. 常驻任务，每秒执行一次并正常停机

现在让一个后台任务每秒打印一次时间。父进程观察约 3 秒，查看子进程信息，再通知它停止。

这次会用到两个对象。`ProcessRegistry` 是注册器，保存要启动的进程定义和运行信息。`ProcessSupervisor` 是监管器，在独立运行时负责启动、发出停止请求和回收子进程。

新建 `worker.php`，复制以下完整代码。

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

```bash
php worker.php
```

输出类似下面这样。每一行时间前的数字是子进程 PID，应与父进程查到的 PID 一致。

```text
时钟启动，PID 42020
[42020] 10:30:01
[42020] 10:30:02
父进程查到 PID 42020，第 1 代
时钟已停止
```

根据定时器触发时机，可能会多打印一行时间。`sleep(3)` 只控制演示时长，不能用来判断业务是否已准备好。

**为什么这次 `run()` 返回后进程仍在运行？** 通过注册器启动的自定义进程会在进入业务前登记、立即上报一次心跳，之后每 100 毫秒自动上报。即使删掉打印时间的业务定时器，心跳也会让空闲进程继续运行。

**怎样让它一直运行？** 把 `sleep(3);` 换成 `fgets(STDIN);`，在交互式终端里运行。时钟会一直走，按回车后父进程继续执行查询和停机代码。

**谁负责清理？** 组件会撤销自己的心跳和 Pipe 监听。业务创建的定时器、连接和协程由业务清理。`onShutDown()` 可能在业务初始化完成前触发，也不保证此时有协程环境。进程被强杀时可能根本没有机会执行它。

<a id="config"></a>

## 4. 配置进程，启动多个实例

一个类可以启动多个进程。记住三个不同的值就能区分它们。

| 值 | 示例 | 什么时候变化 |
| --- | --- | --- |
| `processId`，也叫 Key | `clock/0` | 你给任务起的唯一编号，重启后沿用。省略时自动生成，可用 `getProcessId()` 读取 |
| `pid` | `42011` | 操作系统给本次运行分配的编号，重启后通常变化，也可能被复用 |
| `generation`，也叫代次 | `1`、`2` | 同一个注册器、同一个 Key 每成功登记一次就加一 |

### 让两个时钟一起运行

复制一份 `worker.php`，命名为 `clocks.php`。在新文件里保留文件开头和 `ClockProcess` 类，把从 `$config =` 开始到文件末尾的内容替换为下面这段。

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

运行 `php clocks.php`。现在应当能看到 `clock/0` 和 `clock/1` 两个不同的 PID。每次 `wait()` 最多处理一个受管子进程的退出，所以这里需要循环回收。

### 配置时机

| 配置 | 默认值与约定 |
| --- | --- |
| `new ProcessConfig('clock/0')` | Key 在构造时确定，最多 63 字节。每个实例新建一份配置，Key 在同一注册器中唯一 |
| `setProcessName('demo-clock')` | 注册前必填，最多 256 字节。用于展示和设置进程标题，可以重复 |
| `setProcessGroup('clocks')` | 注册前必填，最多 128 字节。可将同类任务放在一组 |
| `setArg($value)` | 默认 `null`，可传入数组、字符串等，子进程通过 `run($arg)` 接收 |
| `setEnableCoroutine(true)` | 默认开启协程。普通进程可以关闭，TCP 和 Unix Socket 服务必须开启 |
| `setPipeType(...)` | 默认关闭进程管道，按需开启 |

名称和分组都不能只包含空白字符。各项设置可以链式调用。建议先配好再注册，特别是 Pipe 和协程选项，首次取得原生进程句柄后就不要再改。挂载或启动后，注册器不再接受新定义。

普通 PHP 变量在父子进程中各有一份。子进程修改 `$arg` 里的普通数组，父进程看不到这个变化。需要传递消息时可用 [Pipe](#more)，共享计数器可参考下文的 HTTP 示例。

<a id="supervisor"></a>

## 5. 独立运行时，如何停止和重启

**选择一种运行方式。** 在专用的命令行父进程中、协程外启动 `ProcessSupervisor`。一个注册器只交给一个运行方。

| 需求 | 调用方式 |
| --- | --- |
| 启动全部进程，一直等到全部退出 | `$supervisor->run()`，内部已经调用 `start()` |
| 父进程还要查询、发命令或处理信号 | `$supervisor->start()`，之后由父进程调用 `wait()` 或 `wait(false)` |

不要先调用 `start()` 再调用 `run()`。使用监管器后，子进程统一通过它回收，不再自行调用原生 `Process::wait()`。

### 常用操作

以下方法都由启动这些子进程的父进程调用。`clock/0` 是注册时指定的 Key。

| 方法 | 作用 |
| --- | --- |
| `stop('clock/0')` | 发出 SIGTERM，请求子进程清理并退出。回收后不再拉起 |
| `restart('clock/0')` | 请求旧进程退出，等 `wait()` 回收后再启动一次 |
| `startProcess('clock/0')` | 单独启动已注册、当前没有待回收子进程的任务，返回新 PID |
| `kill('clock/0')` | 发出 SIGKILL 强制终止。仅在确有需要时使用，业务清理可能来不及执行 |
| `shutdown()` | 请求全部进程停止，取消重启。调用后仍需回收 |
| `hasChildren()` | 是否还有待回收的子进程，包括已退出但尚未回收的进程 |
| `wait()` / `wait(false)` | 前者阻塞等待，后者立即检查。处理一次受管退出返回 `true` |

`stop()`、`restart()`、`kill()` 返回 `true` 只表示请求已受理。没有对应的受管进程时返回 `false`。`wait(false)` 返回 `false` 时，子进程可能仍在运行。

### 进程意外退出后怎么办

独立运行时，进程退出后默认不会自己重启。下面演示**只在异常退出时额外尝试一次**。复制一份第 3 节的 `worker.php`，命名为 `retry.php`。在新文件中保留 `$supervisor = new ProcessSupervisor($registry);` 这一行以及它之前的内容，将它后面的内容替换为以下代码。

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

运行 `php retry.php`。正常运行约 10 秒后，父进程请求停机并打印退出信息。

想验证重启策略，可以在 `retry.php` 的 `ClockProcess::run()` 方法体开头临时加一行 `throw new RuntimeException('模拟任务失败');`。再次运行时，出现异常日志是预期结果。你会看到同一个 Key 先后对应两个 PID，第二次失败后父进程结束。试完记得移除这一行。

- `onShutDown()` 是**子进程**的清理通知，`onProcessExit()` 是**父进程**回收后的通知。即使子进程来不及登记或清理，父进程仍能收到退出结果。
- 回调里返回 `true` 表示希望重新拉起。请勿在回调里再次调用 `wait()` 或手动启动同一个 Key。主动停止、强杀或整体关闭后，回调返回 `true` 也不会重启。
- 示例的 `$retried` 只管理一个任务。多个任务独立计数时，可用 Key 作为数组下标。若需要延迟重试，应由父进程调度，避免在退出回调中长时间阻塞。

更多示例见[手动停止与恢复](design.md#example-j)和[关闭超时后强制停止](design.md#example-k)。

<a id="server"></a>

## 6. 已有 Swoole Server，怎样挂载后台任务

如果应用已经有 Swoole Server，把注册器交给 Server 即可。同一批进程不要再用 `ProcessSupervisor` 启动。

下面是一个可独立运行的 HTTP 服务。后台进程每秒给共享计数器加一，HTTP Worker 读取计数器和后台进程信息。新建 `server.php`。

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

在第一个终端运行 `php server.php`，保持它运行。在第二个终端执行以下命令，也可以用浏览器打开同一地址并刷新。

```bash
curl http://127.0.0.1:9501/
```

```json
{"count":3,"pid":42012,"generation":1}
```

等几秒再请求一次，`count` 应该变大。回到第一个终端按 `Ctrl+C` 停止演示。端口被占用时，同时修改代码和访问地址中的 `9501`。

`attachToServer()` 要放在 `$server->start()` 之前。它只提交进程定义。各进程启动先后没有保证，所以第一次请求时 `pid` 和 `generation` 可能还是 `null`。Server 模式下的进程拉起与回收由 Swoole 管理。

<a id="monitor"></a>

## 7. 查看运行信息

在持有同一个 `$registry` 的进程里查询。比如把下面这行放在 `worker.php` 的 `sleep(3);` 后面，或者在 HTTP 请求回调中读取。

```php
print_r($registry->getProcessInfoList());
```

| 你想知道什么 | 调用方法 |
| --- | --- |
| 注册了哪些自定义进程 | `$registry->getProcessList()` |
| 取得某个进程对象，例如给它发消息 | `$registry->getProcess('clock/0')` |
| 查询一个进程最近的运行信息 | `$registry->getProcessInfo('clock/0')` |
| 查询全部运行信息，包括主动登记的原生 Worker | `$registry->getProcessInfoList()` |

`addProcess()` 把定义放进注册器。子进程启动并成功登记后，才有运行信息。单条查不到时返回 `null`，列表没数据时返回 `[]`。在另一个终端重新 `new ProcessRegistry()` 会得到一份独立的数据，无法看到已有服务的进程。

### 怎么读这些数字

| 字段 | 用途 |
| --- | --- |
| `processId`、`processName`、`processGroup` | 识别任务、名称和分组 |
| `pid`、`parentPid`、`generation` | 当前记录所属的进程、父进程和代次 |
| `registeredAt`、`lastHeartbeatAt`、`shutdownAt` | 登记、最近一次心跳、上报关闭的时间，单位为 Unix 毫秒 |
| `lastHeartbeatDelayMs`、`maxHeartbeatDelayMs`、`maxHeartbeatDelayAt` | 最近延迟、最大延迟，以及首次出现最大延迟的时间 |
| `memoryUsage`、`memoryPeakUsage` | PHP 内存用量和峰值，单位为字节 |

例如，两次心跳相隔 350 毫秒，扣除正常间隔 100 毫秒，本次延迟约 250 毫秒。首拍还没有上一次采样，延迟为 `null`。可以在 PHP 里用 `date('H:i:s', intdiv($info['registeredAt'], 1000))` 把登记时间转成时分秒。

**有 PID 不等于进程还活着。** 进程被强杀时可能没有 `shutdownAt`，旧记录仍会保留。排查卡顿可以观察最近心跳时间是否持续更新。排查频繁重启可以连续查询同一个 Key，观察 `generation` 和 `registeredAt` 是否不断变化。业务是否已经可以接单，需要由业务另行判断。

### 把原生 Worker 也加入观测

`AbstractProcess` 通过注册器启动后已自动上报，无需手动登记。Swoole 自己创建的 Worker 由宿主接入。

1. 在 `WorkerStart` 中调用 `$registry->registerCurrent("worker/{$workerId}", "http-{$workerId}", 'http')`，保存返回的 `ProcessReporter`。
2. 立即调用一次 `$reporter->heartBeat()`。成功后由业务用 `Swoole\Timer::tick()` 按 `ProcessReporter::HEARTBEAT_INTERVAL_MS` 调度后续采样。
3. `heartBeat()` 返回 `false` 时只停掉该定时器。异步重载期间，新 Worker 可能已经接管了这个 Key，旧 Worker 可以继续处理手上的请求。
4. 在 `WorkerExit` 或 `WorkerStop` 中清理定时器，并调用 `$reporter->shutdown()` 结束上报。

完整代码见[原生 Worker 的登记、心跳与退出回调](design.md#example-c)。同一个 Worker 每次启动只登记一次，Key 不要与自定义进程重复。

<a id="more"></a>

## 8. 进阶用法

### 通过 Pipe 给子进程发消息

Pipe 是进程间传递消息的管道，默认关闭。要让子进程在收到消息时执行回调，需要在创建句柄前配置管道类型并开启监听。

```php
$config->setPipeType(\EasySwoole\Process\PipeType::DGRAM)
    ->setEnablePipeEvent(true);
```

在子类中实现 `protected function onPipeReadable(\Swoole\Process $process): void`，通过 `$process->read()` 读取数据。发送端使用已有句柄的 `write()`。如果打开了监听却一直不读，可能反复触发可读事件。

- `DGRAM` 适合按条发送短消息。`STREAM` 是连续字节流，需要业务自己划分消息边界。
- 开启 `setRedirectStdinStdout(true)` 时须选择 `STREAM` 并关闭可读监听。组合错误时，异常会指出 Key、进程类名和原因。

参见 [Worker 向自定义进程发送消息](design.md#example-h)。

### 创建 TCP 或 Unix Socket 服务

| 场景 | 继承的类 | 传入的配置 |
| --- | --- | --- |
| 监听本机 TCP 端口 | `AbstractTcpProcess` | `new TcpProcessConfig('127.0.0.1', 9502)` |
| 同一台机器上的进程通过文件路径通信 | `AbstractUnixProcess` | `new UnixProcessConfig('/tmp/my-app.sock')` |

这些类位于 `EasySwoole\Process\Socket`。设置名称和分组后，注册、挂载与普通进程相同。基类已提供监听循环，业务实现 `onAccept()` 处理连接并负责关闭客户端。默认每个连接使用独立协程，设为 `setAsyncCallback(false)` 可串行处理。

Unix Socket 路径应由当前服务独占。重写 `onShutDown()` 时记得调用 `parent::onShutDown()` 关闭监听。参见 [Socket 配置示例](design.md#example-g)和[监听与连接处理](design.md#socket-lifecycle)。

<a id="faq"></a>

## 9. 常见问题

**Composer 提示缺少 `ext-swoole`，但网站能用 Swoole？**

检查终端执行的 `php --ini` 和 `php --ri swoole`。网站与命令行可能使用不同的 PHP 版本或配置文件。先让命令行加载所需扩展，再执行 Composer 安装。

**提示找不到 `vendor/autoload.php` 或 `EasySwoole\Process` 下的类？**

确认已经安装依赖，示例脚本与 `vendor/` 在同一级目录。若把脚本放进 `scripts/`，加载路径要改为 `dirname(__DIR__) . '/vendor/autoload.php'`。

**为什么 `run()` 写完了，终端一直不退出？**

通过注册器启动的进程会自动心跳。一次性任务可以照第 2 节直接启动。常驻任务请由父进程发起停止并回收。如果已经触发 `onShutDown()`，检查自己创建的定时器、监听和协程是否还在运行。

**为什么心跳停了，或者发出停止请求后没有立即响应？**

业务长时间占用执行线程会推迟心跳和信号处理。检查是否有无休止的计算循环或阻塞调用。在协程中等待时可以用 `Swoole\Coroutine::sleep()` 让出执行权。示例里的 `sleep(3)` 只用在独立的父进程中。

**为什么进程抛异常后退出了？**

自定义进程会先把原始异常交给 `onException(Throwable $throwable)`。默认实现向上抛出，组件会为未处理的异常补充进程身份。如果异常被包装为 `EasySwoole\Process\Exception\ProcessException`，可以通过 `$exception->getPrevious()` 获取导致它的异常。要让消费者跳过一条失败的任务继续工作，请在处理这条任务的循环内部捕获异常。仅在 `onException()` 里记日志并返回，不会让已经退出的业务循环继续执行。

**为什么报重复注册或注册已关闭？**

同一个进程类可以注册多次，每次都要创建新实例并使用独立的 Key。所有 `addProcess()` 调用都应放在 `attachToServer()` 或监管器启动之前。重启已有任务使用 `restart()`，已回收的任务用 `startProcess()` 恢复。

## 进一步阅读

- [接口与调用示例](design.md#code-definition) · [进程生命周期与异常处理](design.md#process-errors)
- [设计原则与运行约定](rfc.md) · [异步重载时的心跳归属](design.md#single-table)
- [Apache License 2.0](LICENSE)
