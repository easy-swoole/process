# EasySwoole Process 设计文档

**状态：设计冻结**

本文与 [RFC](rfc.md) 共同确定组件职责、公开接口及运行语义。组件遵循 [RFC 的设计原则](rfc.md#design-principles)。第 4 节[代码定义](#code-definition)集中列出目录、依赖关系、方法和调用示例。

## 1. 一个 Registry，两种运行方式

`ProcessRegistry` 负责定义、Server 挂载、运行时登记与查询。应用决定将这组定义挂载到 Swoole Server，或把 Registry 传给公开的 `ProcessSupervisor`。前者由 Swoole 管理子进程，后者由专用父进程独立监管。单个 `AbstractProcess` 仍可脱离 Registry 使用。

```text
应用在 fork 前构造 ProcessRegistry
    │
    ├── 收集定义    Task / Crontab / RPC 等调用 attach($registry)
    │               或业务直接调用 $registry->addProcess(...)
    │
    └── 选择运行方，由运行入口调用一次 closeRegistration() 关闭注册
        ├── Server 托管    $registry->attachToServer($server) → $server->start()
        └── 独立监管       new ProcessSupervisor($registry)
                           ├── run()           整体启动并阻塞回收
                           └── start()         宿主自行调用 wait() 或 wait(false)
                               两种方式均在父进程回收后执行 onProcessExit（若已设置）

入口    已绑定 Registry 的 AbstractProcess 在子进程中重置一次 PHP 内存峰值
登记    AbstractProcess → Registry::registerProcess($process) ┐
        原生 Worker     → Registry::registerCurrent(...)     ┴→ ProcessTable::register($registration) → 代次
        Registry 以本代身份和同一份 ProcessTable 创建 Reporter
首拍    受管自定义进程登记后立即上报，成功后每 100 ms 调度。原生 Worker 由宿主调度。
运行    基类或宿主的 Timer → Reporter::heartBeat() → ProcessTable::heartBeat()
停止    创建者撤销 Timer   → Reporter::shutdown()  → ProcessTable::shutdown()
查询    Registry::getProcessInfo($processId) → ProcessTable::get($processId)
        Registry::getProcessInfoList()       → ProcessTable::all()
```

| 数据 | 所在位置 | 用途 |
| --- | --- | --- |
| 自定义进程定义 | 按 `processId` 索引的本地 PHP 集合 | 父进程查重、取得进程对象、统一挂载或独立启动 |
| 当前代运行记录 | fork 前创建的一张 `Swoole\Table` | 按 Key 读取登记身份、本代采样和关闭通知 |
| 监管状态 | 仅在独立运行的父进程内，由 `ProcessSupervisor` 维护 | 记录监管父进程 PID、Key 与未回收 PID 的对应关系、单进程管理意图和整体关闭标记 |

**单例由主框架提供。** 组件中的 `EasySwoole\Process\ProcessRegistry` 可以直接构造，不依赖主框架，也不主动查找全局对象。不同 Registry 的定义和共享表彼此隔离。框架要在 fork 前创建并传递同一实例，不能让每个 Worker 首次访问时各建一张表。fork 后普通 PHP 对象属性是本地副本。单独启动的 CLI 通过 Bridge 访问运行中服务。

### 职责划分
- **定义与登记。** 父进程用 `addProcess()` 收集自定义进程定义。首次挂载或整体启动时，运行方通过 `closeRegistration()` 关闭定义注册。子进程进入原生回调后才登记。Reporter 直接向内部 ProcessTable 提交采样和关闭通知。只有 ProcessTable 操作原生表。
- **监管依赖。** `ProcessSupervisor` 从传入的 Registry 取得定义和原生句柄。Registry 不持有监管器，不管理子进程，不记录运行模式。Server 模式无需创建 Supervisor。独立运行时，父进程根据[管理请求](#supervisor-control)和[退出回调](#supervisor-exit)决定是否再次启动。
- **控制通道与业务 Pipe 独立。** 停止和重启由拥有控制权的一方执行，不要求每个子进程开启业务 Pipe。关闭 Pipe 不影响父进程按本地句柄回收。
- **业务自行判断可服务状态。** 进程登记、持续采样都不能证明 Task 可以接单或 RPC 服务可用。接单、服务发布与排空由各业务组件管理。
- **心跳由事件循环的使用方调度。** 自定义进程由 `AbstractProcess` 调度，原生 Worker 由宿主调度。Registry 与 Reporter 均不创建、保存或清理定时器。

源码目录、类的职责、方法与调用示例见[第 4 节「代码定义」](#code-definition)。

<a id="process-defaults"></a>

## 2. 自定义进程

### 默认配置与绑定时机

`AbstractProcess` 仅接收一个 `ProcessConfig`。Unix/TCP 配置继承它并增加监听参数。Pipe 默认关闭。所有接入 Registry 的自定义进程强制心跳，周期固定为 100 ms，不提供开关或间隔配置。

| 配置 | 默认值 | 约定 |
| --- | --- | --- |
| `processId` | 构造时自动生成 | 可显式指定，构造后只读。最多 63 字节，允许纯数字字符串 |
| `processName`、`processGroup` | `''` | 名称最多 256 字节，分组最多 128 字节。注册时均必填，拒绝空串和全空白。名称与分组允许重复 |
| `arg` | `null` | 原样传给 `run($arg)`，可携带 fork 前创建的共享对象 |
| `enableCoroutine` | `true` | 普通进程可关闭。Unix/TCP 服务由调用方保证开启 |
| `redirectStdinStdout` | `false` | 开启重定向须选择 STREAM 并关闭可读监听。开关重定向不修改 Pipe 类型 |
| `pipeType` | `PipeType::NONE` | 默认不创建 Pipe。可显式选择 `PipeType::STREAM` 或 `PipeType::DGRAM` |
| `enablePipeEvent` | `false` | 控制基类是否监听可读事件并分发给 `onPipeReadable()`。不创建管道，也不代业务读取 |

**配置使用约定。** `processId` 在构造时确定，通过 `getProcessId()` 读取。Socket 子类的 `socketFile`、`host` 和 `port` 同样只有 Getter。所有配置都须在注册定义或首次取得原生句柄前设置完毕，以先发生者为准。这一约定同样适用于名称、分组、业务参数、Pipe、协程和 Socket 选项。任一操作成功后再修改配置属于错误用法。组件不复制、不冻结配置，也不追踪后续写入。调用方负责越界修改、绕过 Setter 或重写 Getter 的后果。

**获取句柄与注册定义可以交换顺序。** `addProcess()` 检查注册是否开放、名称与分组、Key 和对象归属，通过 `bindRegistry()` 关联实例，不创建或重建原生句柄。`getSwooleProcess()` 延迟创建并缓存同一原生对象，独立监管回收后再次启动也复用它。子进程进入原生回调时再读取绑定的 Registry，避免提前取得句柄时固定了空引用。

[Pipe 组合](#pipe-setters)由先执行的一方校验。TCP 和 Unix 服务由调用方保证协程开启、监听参数合理。

脱离 Registry 直接启动时没有注册步骤，不执行注册时的名称和分组必填检查，也不创建 Reporter 或心跳。信号处理和业务钩子仍然生效。已绑定的定义由 Server 或 `ProcessSupervisor` 统一启动。调用方不得绕过选定的运行方另行启动、重复挂载，或在已挂载、已启动后再绑定定义。

业务直接使用 `Swoole\Timer::tick()`、`after()` 和 `clear()`。基类不跟踪业务 Timer ID，也不拦截业务定时回调的异常。业务可在 `onShutDown()` 中取消周期任务，避免残留事件阻止退出。

### 原生入口与事件归属

1. 父进程准备配置、共享资源及原生句柄。连接、客户端和监听 Socket 在子进程内建立。
2. 进入自定义进程原生回调时，若已关联 Registry，先调用一次 `memory_reset_peak_usage()`，再调用 `registerProcess($this)` 登记。取得 Reporter 后立即同步调用一次 `heartBeat()`。返回 `true` 才按 `ProcessReporter::HEARTBEAT_INTERVAL_MS` 创建 100 ms 周期 Timer，返回 `false` 只跳过 Timer，继续第 3 步。
3. 安装 SIGTERM 处理器和 PHP 退出兜底，按配置安装 Pipe 监听并设置进程标题。入口准备正常完成后通过 `invokeRun()` 调用一次 `run($arg)`。配置 Getter 按约定同步返回。`$cleaned` 仅用于防止 `cleanup()` 重复执行。
4. `run()` 可以同步执行、创建协程、注册事件或直接返回。不要在入口返回时无条件清理。协程模式由 Swoole 驱动事件循环，非协程模式由基类在 `run()` 返回后驱动。组件不修改宿主全局 `wait_signal` 选项。

**调度边界。** 信号处理器生效前进程被终止，按意外退出处理，不保证关闭通知。处理器生效后仍需获得调度机会。同步阻塞、忙循环或协程长期不让出执行权，都可能推迟心跳、Pipe 和信号回调。业务自行选择执行方式，组件不另开线程或进程代为调度。

脱离 Registry 时不重置内存峰值，也不创建 Reporter 和心跳 Timer。正常登记和首拍均不代表业务已经可以接单。

**进程标题。** Server 进程模式下，`addProcess()` 挂载的 [自定义进程在 fork 后进入回调](https://github.com/swoole/swoole-src/blob/v6.2.4/src/server/process.cc#L150-L168)。与独立启动一样，基类只在子进程内、有名称时直接调用 [`cli_set_process_title()`](https://www.php.net/manual/en/function.cli-set-process-title.php)，不按平台或协程开关分支。返回 `false` 时保留登记名，继续启动。组件不屏蔽警告。若宿主将警告转换为异常，按第 3 节的入口准备异常处理。

| 资源 | 谁负责释放 |
| --- | --- |
| 业务 Timer、连接和协程 | 由创建它们的业务代码负责。停止时先阻止新任务，再自行取消、唤醒或排空 |
| 自定义进程的心跳 Timer | `AbstractProcess` 保存并清理自己的 Timer ID |
| 原生 Worker 的心跳 Timer | 宿主创建并清理。`WorkerExit` 与 `WorkerStop` 复用同一清理路径 |
| Pipe 可读监听 | 开启 `enablePipeEvent` 时由基类注册和清理，业务可提前撤销。关闭该选项时由业务自行管理事件 |
| SIGTERM | 仅由自定义进程入口管理自己的处理器。登记原生 Worker 不安装信号回调 |

<a id="pipe-review"></a>

### Pipe 默认关闭，按需启用

普通自定义进程与 Unix/TCP 服务默认无 Pipe、无可读监听。显式选择 STREAM 或 DGRAM 后，业务可以自行读写，也可由基类监听可读事件。标准流重定向要求 STREAM，数据通过标准流读取。

**受管自定义进程空闲常驻。** 已接入 Registry 的进程由基类的心跳 Timer 维持事件循环。空入口和最后一个业务任务完成都不会触发退出，无需额外创建 Pipe、等待协程或业务定时器。

| 场景 | Pipe | 心跳 | `run()` 返回后的行为 |
| --- | --- | --- | --- |
| 已登记，空入口或最后一个业务任务已完成 | NONE | 固定 100 ms | 当前 PID 继续运行，代次不变，周期采样 |
| 仅向父进程写入一条消息 | DGRAM 或 STREAM | 固定 100 ms | 子进程无须监听，发送后仍常驻 |
| 业务自行调用 `read()` | DGRAM 或 STREAM，`enablePipeEvent=false` | 固定 100 ms | 业务负责读写，组件不注册第二个读者 |
| 通过 `onPipeReadable()` 接收消息 | DGRAM 或 STREAM，`enablePipeEvent=true` | 固定 100 ms | 基类负责监听，回调负责读取，撤销心跳不影响监听 |
| 一次性任务仍需登记 | NONE | 固定 100 ms | 业务完成任务后自行安排退出，仅返回不会退出进程 |
| 脱离 Registry 单独启动 | 按需 | 无自动心跳 | 由业务事件及原生事件循环决定何时退出 |

- **显式配置。** Swoole 原生重定向使用 STREAM。基类在注册或首次取句柄时拒绝冲突组合，不改写配置。详见 [Pipe 组合规则](#pipe-setters)和 [Swoole 6.2.4 进程构造](https://github.com/swoole/swoole-src/blob/v6.2.4/ext-src/swoole_process.cc#L309-L349)。
- **监听归属。** 开启 `enablePipeEvent` 后，业务可以调用 `Swoole\Event::del($process)` 提前撤销监听。基类在停机时只检查该 Pipe 是否仍有可读监听，不识别回调归属。业务用 `Event::set()` 替换回调或撤销后重新注册时，新监听也可能被基类移除，后果由业务承担。
- **回调约定。** 有可读事件就调用 `onPipeReadable($process)`，返回类型为 `void`。基类不读取数据、不判断对端是否发送或关闭，也不根据回调结果撤销监听。业务处理实际读取结果、STREAM 分帧与部分写入、DGRAM 报文、EOF 和异常。基类不检查是否重写回调。开启监听却未消费数据引起的空转由业务负责。
- **独立运行。** Supervisor 回收后再次启动同一原生句柄，沿用已有 Pipe。组件不排空、重放或隔离上一代的数据，不修复业务关闭的句柄。消息归属、其他资源及协议状态交由业务处理。参见 Swoole 6.2.4 的 [Pipe 创建](https://github.com/swoole/swoole-src/blob/v6.2.4/ext-src/swoole_process.cc#L329-L347)和 [原生启动](https://github.com/swoole/swoole-src/blob/v6.2.4/ext-src/swoole_process.cc#L704-L726)。
- **Server 托管。** 业务主动退出后，Server 仍可能重新拉起进程。只执行一次的任务还需考虑宿主的重启策略。

<a id="process-errors"></a>

## 3. 关闭、异常和强杀

### 3.1 何时通知停机

`run()` 是入口，`onShutDown()` 是独立的停机通知。只要首次进入 `cleanup()`，就给 `onShutDown()` 一次执行机会。基类只用私有标记防止清理重入，不记录 `run()` 是否已经执行，也不向子类公开停止标记。

| 事件 | 处理约定 |
| --- | --- |
| 信号处理器生效前终止、SIGKILL 或崩溃 | 不依赖进程内回调。已成功登记的记录保留，进程所有者负责回收 |
| 重置内存峰值、登记、首拍、Timer 或其他入口准备抛错 | 通知原始异常，中止准备，清理已有资源并通知业务。钩子处理后也不进入 `run()`，不强制退出码。首拍返回 `false` 只跳过 Timer |
| `run()` 正常返回 | 不触发关闭，心跳和其他事件仍可执行 |
| 首次实际处理 SIGTERM | 立即进入清理，不等待 `run()` 返回。业务可唤醒等待中的循环 |
| 关闭期间再次收到信号 | 不重入、不重复调用钩子，不提前销毁排空中的业务资源 |
| 自然退出或 PHP shutdown 兜底 | 仅在尚未清理时进入同一入口，允许事件循环已经结束、Timer 或监听已不存在 |
| 业务主动调用 PHP `exit()` 或原生 `Process::exit()` | 遵循 Swoole 当前环境的行为。若产生可捕获的 `Throwable`，按第 3.3 节处理。直接终止时不保证执行 PHP 清理 |

子进程的 `onShutDown()` 通知业务开始清理。独立监管的 `onProcessExit()` 在父进程实际回收子进程后触发。前者缺失不影响后者。原生退出路径见 [Swoole 的 PHP exit 处理](https://github.com/swoole/swoole-src/blob/v6.2.4/ext-src/swoole_coroutine.cc#L187-L267)和 [Process::exit()](https://github.com/swoole/swoole-src/blob/v6.2.4/ext-src/swoole_process.cc#L1028-L1052)。

### 3.2 清理顺序

1. `cleanup()` 只在句柄所属进程执行一次。持有心跳 Timer ID 时直接调用 `Timer::clear()`。业务可以提前撤销 Pipe 监听，因此移除前仍通过 `Event::isset()` 确认可读监听存在。
2. 撤销事件后通知 Reporter 停报。这些操作共用一个 `try`，任一步抛错就跳过其余内部步骤，交给 `dispatchException()` 处理。`finally` 始终调用无参数的 `onShutDown()`。此时业务入口可能尚未运行、初始化到一半、正在处理任务或已经返回。业务自行检查资源状态并负责停止接单、唤醒等待和排空工作。
3. Unix/TCP 服务通过父类 `onShutDown()` 关闭已有监听。覆盖父类时如何处理见[第 9 节](#socket-lifecycle)。
4. 退出兜底安装前可捕获的准备异常，由入口直接走同一清理路径。

组件不检查 `Timer::clear()`、`Event::del()` 和监听 Socket 的 `close()` 返回值。返回 `false` 时继续后续流程，不重试、不补抛异常。周期心跳失效时也遵循这一约定，调用 `Timer::clear()` 后清空本地 Timer ID。释放操作直接抛出的异常按第 3.3 节处理。

**不保证钩子运行在协程或活跃事件循环中。** 尤其在 PHP shutdown 阶段，业务应自行判断能否执行协程等待或异步操作。组件不创建额外的协程容器，不调用全局 `Timer::clearAll()` 或 `Event::exit()`。关闭通知与实际退出可能相隔很久，强制终止和期限由进程所有者决定。

### 3.3 异常如何传递

**每个独立入口对本次捕获的异常通知一次，钩子外层再决定是否包装。** 自定义子进程将业务回调抛出的原始 `Throwable` 交给 `onException($throwable)`，包括业务主动创建或转发的 `ProcessException`。钩子默认重抛原对象，不增加阶段参数。正常返回表示已经处理。

| 抛错位置 | `onException()` 正常返回后的行为 |
| --- | --- |
| 入口准备，包括重置内存峰值、登记、首拍、创建 Timer、安装信号或 Pipe 监听 | 中止后续准备，进入 `cleanup()`，不调用 `run()`。不强制非零退出码 |
| `run()`、`onPipeReadable()` | 结束本次调用，不自动重试或停机。业务自行处理只剩心跳的情况 |
| `onListenReady()` | 异常已传出 `run()`，不会进入接收循环 |
| 串行 `onAccept()` | 结束本次连接回调，监听仍有效时继续接收下一条连接 |
| 并发 `onAccept()` | 结束当前连接协程。已交付的连接由业务释放 |
| 周期心跳 | 结束本次采样，不把异常转换成 `false`，不补登记或追加重试 |
| SIGTERM、停报或 `onShutDown()` 中的清理操作 | 按第 3.2 节继续必要的清理，不重做失败操作 |

| 钩子向外抛出的对象 | 钩子外层如何传播 |
| --- | --- |
| `ProcessException` | 直接抛出同一对象，保留消息、错误码和已有异常链 |
| 其他 `Throwable` | 构造一次 [ProcessException](#process-exception)，`previous` 指向钩子实际抛出的对象 |

同步调用沿栈向上传播。并发连接协程、心跳 Timer、Pipe 等回调在各自入口捕获异常。钩子抛出的异常直接向外传播，该入口不递归调用钩子。准备阶段即使继续抛出，也须通过 `finally` 给清理留出执行机会。

组件不保存已经通知过的异常对象。业务自行捕获、转发或重抛同一对象，可能让它在不同入口分别触发通知。例如 `run()` 抛出一个异常，钩子处理后返回，稍后的 `onPipeReadable()` 又抛出同一对象，钩子会收到两次通知。业务自行处理这种重复通知，改抛其他异常时自行保留原链。

例如，串行 `onAccept()` 抛出 `RedisException`，`handleConnection()` 将它交给 `onException()`。钩子正常返回时继续接收下一条连接。钩子重抛原对象时，组件只包装一次，直接向外传播。若业务起初就抛出 `ProcessException`，同样通知一次，默认重抛后没有新包装。清理时独立发生的新故障另行分发。

**宿主自行处理的范围。** 业务自行创建的 Timer、协程及原生 Worker 事件由创建方处理。Reporter 和 ProcessTable 直接传递底层异常，不调用业务钩子，不包装 `ProcessException`。组件不全局拦截异常，也不收集多重异常。

<a id="code-definition"></a>
<a id="registry-api"></a>

## 4. 代码定义

本章列出源码目录、依赖关系、方法签名和调用示例。签名覆盖组件声明的公开接口和子类扩展点。`@internal` 标明包内协作接口，即使 PHP 可见性为 `public` 或 `protected`，也不作为业务扩展点。私有实现只在相关段落中说明关键职责。独立监管的公开契约见 [RFC 第 7 节](rfc.md#supervisor-api)，父进程的控制与回收流程见[第 8 节](#registry-runtime)。

[目录与依赖](#dependencies) · [配置](#process-config) · [业务基类](#abstract-process) · [注册与查询](#process-registry) · [上报](#reporting) · [独立监管](#process-supervisor) · [进程异常](#process-exception) · [内部表与校验](#internals) · [Socket](#socket-api) · [调用示例](#examples)

<a id="dependencies"></a>

### 4.1 源码目录与依赖

运行依赖为 PHP `^8.2` 和 `ext-swoole >=6.2.0`。Composer 将 `EasySwoole\Process\` 映射到 `src/`。下列类和枚举均位于该命名空间或其子命名空间内。

```text
src/
├── AbstractProcess.php         自定义进程入口与钩子
├── ProcessConfig.php           单个进程的配置
├── PipeType.php                Pipe 类型枚举及对应原生参数值
├── ProcessRegistry.php         收集定义、挂载 Server、登记与查询
├── ProcessReporter.php         当前进程的上报句柄
├── ProcessSupervisor.php       整体和单独启动、回收、停止、强杀与重启
├── Exception/
│   └── ProcessException.php    自定义进程身份、错误消息和原始异常
├── Internal/
│   ├── ProcessIntent.php       独立监管的管理意图枚举
│   ├── ProcessRegistration.php 单次登记的只读参数
│   ├── ProcessSource.php       自定义与原生进程的来源枚举
│   ├── ProcessTable.php        登记换代、分组写入与代次校验
│   └── Validation.php          进程 Key、名称与分组校验
└── Socket/
    ├── AbstractSocketProcess.php TCP 和 Unix 的内部公共实现
    ├── AbstractUnixProcess.php   Unix Socket 服务进程
    ├── UnixProcessConfig.php     Unix Socket 监听路径和选项
    ├── AbstractTcpProcess.php    TCP 服务进程
    └── TcpProcessConfig.php      TCP 监听地址、端口和选项
```

| 谁在调用 | 需要的对象或原生能力 | 依赖如何取得 |
| --- | --- | --- |
| 业务进程 | `AbstractProcess`、`ProcessConfig` | 业务继承基类并在构造时传入一份配置 |
| `ProcessConfig` | `PipeType`、`Internal\Validation` | 构造时校验 Key，保存各项配置 |
| `Internal\Validation` | PHP 字符串函数 | 仅提供身份校验和字段长度上限，供配置、Registry 与 ProcessTable 共用，无需识别具体配置类型 |
| 主框架、Task 等组件 | `ProcessRegistry` | 主框架在 fork 前创建，同一实例通过 `attach($registry)` 传给各组件。独立应用可直接构造 |
| `ProcessRegistry` | `AbstractProcess`、`Internal\Validation`、`Internal\ProcessRegistration`、`Internal\ProcessSource`、`Internal\ProcessTable`，挂载时需要 `Swoole\Server` | fork 前创建 ProcessTable。绑定自定义进程，校验登记来源，成功登记后创建 Reporter |
| `ProcessSupervisor` | `ProcessRegistry`、`AbstractProcess`、`Internal\ProcessIntent`、`Swoole\Process` | 专用父进程注入 Registry。复用原生句柄启动，以本地 PID 关系发送信号、回收和分发退出事件 |
| `AbstractProcess` | `ProcessConfig`、`PipeType`、`Swoole\Process`、`Event`、`Timer`、可选的 Registry 和 Reporter | 注册或首次取句柄时校验 Pipe 组合，以先发生者为准。绑定 Registry 后在子进程入口取得 Reporter |
| 自定义子进程异常处理 | `Exception\ProcessException`、`AbstractProcess`、`Throwable` | 仅在 `onException()` 外层按需包装，从配置读取身份，构造时取得当前 PID |
| `ProcessReporter` | `Internal\ProcessTable`、时间和内存采样能力 | Registry 创建 Reporter 时传入表和本代身份。后续上报直接调用 ProcessTable |
| `Internal\ProcessRegistration` | `Internal\ProcessSource` | 只在登记时传递身份与来源 |
| `Internal\ProcessTable` | `Internal\ProcessRegistration`、`Internal\Validation` 的长度常量、`Swoole\Table`、`getmypid()` | 封装单张共享表，核对来源与写入归属，管理换代、分组写入和查询 |
| 宿主 Worker 事件处理器 | `ProcessReporter`、`Swoole\Timer` | 宿主登记后自行调度心跳，退出时清理自己的 Timer |
| Bridge 与 CLI | `ProcessRegistry` 返回的进程运行信息 | 查询端接收核验后的数据，不持有可写共享表或进程句柄 |
| `AbstractTcpProcess`、`AbstractUnixProcess` | `AbstractSocketProcess`、各自的配置、`Swoole\Coroutine\Socket` | 各自实现 `run()`，创建并绑定 Socket，向父类传递监听参数 |
| `AbstractSocketProcess`（`@internal`） | `AbstractProcess`、已绑定的 Socket、`backlog`、TCP 或 Unix 配置 | 统一监听、分发连接和关闭监听。进入循环前读取一次 `asyncCallback` |

`Task`、`Crontab`、`Rpc`、`FastCache`、`Bridge` 及框架单例均属于接入方。进程包不依赖它们。示例中的 `Throwable` 指 PHP 的 `\Throwable`，`Socket` 指 `Swoole\Coroutine\Socket`。

<a id="process-config"></a>

### 4.2 PipeType 与 ProcessConfig

`processId` 构造后只读，Socket 配置额外固定监听地址。读取统一使用 Getter。配置类的 Setter 均返回 `static`，链式调用保留具体子类的类型。普通选项的修改时机见[第 2 节](#process-defaults)。

```text
enum PipeType: int
  case NONE = 0
  case STREAM = 1
  case DGRAM = 2

ProcessConfig
  public __construct(?string $processId = null)
  public getProcessId(): string
  public setProcessName(string $name): static
  public getProcessName(): string
  public setProcessGroup(string $group): static
  public getProcessGroup(): string
  public setArg(mixed $arg): static
  public getArg(): mixed
  public setEnableCoroutine(bool $enabled): static
  public isEnableCoroutine(): bool
  public setRedirectStdinStdout(bool $enabled): static
  public isRedirectStdinStdout(): bool
  public setPipeType(PipeType $type): static
  public getPipeType(): PipeType
  public setEnablePipeEvent(bool $enabled): static
  public isEnablePipeEvent(): bool
```

构造时校验 `processId`（最多 63 字节）。名称和分组初值为空串，Setter 仅赋值。`addProcess()` 检查两者必填及长度上限，分别为 256 和 128 字节。无效时抛出 `InvalidArgumentException`，不截断。`arg` 中传递的对象仍由业务管理。

<a id="pipe-setters"></a>

#### Pipe 与标准流重定向的组合规则

`setPipeType()` 只接收 `EasySwoole\Process\PipeType`，传入裸整数等其他类型时 PHP 抛出 `TypeError`。三个 Setter 各自赋值，调用顺序不限。`AbstractProcess` 的两个入口共用私有方法 `validatePipeConfig()`，根据已有的绑定和句柄判断是否需要校验，不增加状态标记。

- 先调用 `addProcess()` 时，`bindRegistry()` 在保存 Registry 引用前校验。之后挂载 Server 或启动 Supervisor 时不再检查 Pipe 组合。
- 先调用 `getSwooleProcess()` 时，基类在创建原生句柄前校验，构造时传入枚举的整数值。后续注册复用句柄，跳过 Pipe 校验，仍检查名称、分组、Key 和对象归属。

| Pipe 类型 | 可选标准流重定向 | 可选可读监听 |
| --- | --- | --- |
| `PipeType::NONE` | 否 | 否 |
| `PipeType::STREAM` | 是，须关闭可读监听 | 是，须关闭重定向 |
| `PipeType::DGRAM` | 否 | 是 |

组合冲突时抛出 `InvalidArgumentException`，消息包含配置中的 `processId`、进程类型和冲突原因。例如依次注册同类的三个消费者，第二个启用了可读监听却没有选择 Pipe 类型，第二次 `addProcess()` 就会抛出异常，消息为 `Process [orders/1] [App\OrderConsumer] Pipe events require STREAM or DGRAM.`

Pipe 校验失败不创建句柄、不调整配置、不绑定对象，也不占用 Key。注册器仍然开放，已注册的定义不受影响。调用方可以修正配置后用同一对象重试。见[显式配置示例](#example-h)。

<a id="abstract-process"></a>

### 4.3 AbstractProcess

`AbstractProcess` 提供四个业务回调和两个底层扩展方法。普通子类只需实现 `run($arg)`。登记、信号处理、事件安装和重复关闭保护由基类内部负责。

```text
abstract AbstractProcess
  public __construct(ProcessConfig $config)
  public getConfig(): ProcessConfig
  public getSwooleProcess(): Swoole\Process

  protected abstract run(mixed $arg): void
  protected onPipeReadable(Swoole\Process $process): void
  protected onShutDown(): void
  protected onException(Throwable $throwable): void

  protected heartbeatTick(int $timerId): void
  protected pipeReadable(Swoole\Process $process): void

  private validatePipeConfig(): void
  @internal final public bindRegistry(ProcessRegistry $registry): void
  @internal protected invokeRun(): bool
  @internal final protected dispatchException(Throwable $throwable): void
```

| 扩展点 | 调用时机 | 业务职责 |
| --- | --- | --- |
| `run($arg)` | 基类完成入口准备后调用一次 | 同步执行、启动消费循环、注册回调或直接返回。业务自行决定何时对外服务 |
| `onPipeReadable($process)` | 显式开启监听后每次收到可读事件时 | 自行读取、处理 EOF 和错误，按需撤销监听。无需返回继续监听的标记 |
| `onShutDown()` | 首次进入清理时，无论 `run()` 是否调用，每次运行最多一次 | 检查自有资源及当前协程环境，停止接单、唤醒等待并安排资源释放 |
| `onException($throwable)` | 每个独立入口对本次捕获的原始异常通知一次 | 正常返回表示已处理。默认重抛，组件按类型决定是否包装。见第 3.3 节 |

- `enter()` 按第 2 节顺序完成登记、立即采样、创建心跳 Timer、安装回调并进入业务。脱离 Registry 时跳过登记和心跳。
- `invokeRun()` 调用 `run()`。正常返回时结果为 `true`，抛错且 `onException()` 处理后返回 `false`，钩子重抛时继续向外传播。该结果仅供 Socket 子类决定是否进入接收循环，不记录就绪状态。普通进程沿用原有事件循环规则。
- `heartbeatTick()` 只处理周期心跳。扩展时应调用 `parent::heartbeatTick($timerId)`，沿用默认采样、失配时撤销 Timer 和异常分发。首拍由 `enter()` 直接执行。
- `pipeReadable()` 是 Pipe 事件入口。子类可在 `parent::pipeReadable($process)` 前后增加逻辑。父类调用 `onPipeReadable()` 并分发该钩子的异常。两个底层扩展方法中自行添加的逻辑抛错时，由子类处理。
- `cleanup()` 按第 3 节停止组件事件、通知 Reporter 和业务，并释放基类资源。它可以在 `run()` 仍在执行时被调用。防重入标记为私有，业务自行维护其停机状态。[示例 B](#example-b) 展示消费者的停机过程。

**停报只影响心跳。** 首拍返回 `false` 时跳过 Timer，照常安装其他回调并调用 `run()`。周期心跳返回 `false` 时撤销自己的 Timer 并清空本地 ID。两种情况都不调用 `cleanup()`，不影响 Pipe、Socket 或业务协程。真正关闭时跳过已撤销的 Timer，其他清理照常执行。

`bindRegistry()` 只允许关联一次，由 `addProcess()` 调用。`enter()` 按进入回调时的绑定关系登记当前对象，将 `arg` 原样传给 `run($arg)`。其他回调可经 `getConfig()` 读取配置。当前执行进程的 PID 用 `getmypid()`。父进程再次启动沿用 `getSwooleProcess()` 的原对象。已退出子进程的 PID 以回收结果为准，最新登记代次与 PID 用 `getProcessInfo()` 观测。

<a id="process-registry"></a>

### 4.4 ProcessRegistry

构造时仅接收正整数容量，默认 2048。非正数抛出 `InvalidArgumentException`。共享表容量由调用方规划，Registry 不按定义数或现有行数做容量预检。实际创建或写入失败按[异常分类](#process-exception)报告。

```text
ProcessRegistry
  public __construct(int $processCapacity = 2048)

  public addProcess(AbstractProcess $process): self
  public getProcess(string $processId): ?AbstractProcess
  public getProcessList(): array
  public attachToServer(Swoole\Server $server): void

  @internal public closeRegistration(): void
  public registerCurrent(string $processId, string $processName, string $processGroup): ProcessReporter
  @internal public registerProcess(AbstractProcess $process): ProcessReporter

  public getProcessInfo(string $processId): ?array
  public getProcessInfoList(): array
```

- `addProcess()` 先检查注册是否开放，再校验并绑定定义。名称或分组为空、全空白或超长时抛出 `InvalidArgumentException`。注册已关闭、Key 被占用或进程对象已绑定时抛出 `LogicException`。
- `closeRegistration()` 只供两个运行入口在父进程内调用。首次调用仅将 `$registrationClosed` 置为 `true`，再次调用抛出 `LogicException`。不提供重新开放注册的方法，详见[第 8.3 节](#registration-boundary)。
- `attachToServer()` 先关闭注册，逐个提交定义。严格判断 `Server::addProcess() === false`，返回编号 `0` 表示成功。失败立即中断，不保存编号或已交付列表，不回滚、不重试，不等待 Server 启动。整体就绪由业务自行标记。

#### 运行时登记

- **自定义进程。** `registerProcess($process)` 由已绑定的子进程入口调用，直接从配置读取 Key、名称和分组。配置构造时已校验 Key，`addProcess()` 已校验名称和分组，子进程不复查。
- **原生进程。** 宿主调用 `registerCurrent()` 时必须传入稳定 Key、名称、分组。按 63、256、128 字节上限校验，拒绝空串和全空白，`"0"` 有效。不占用已有自定义进程的 Key。关闭定义注册不影响此入口。
- **共同路径。** Registry 将三个身份字段、实际 PID 和来源组装为 `ProcessRegistration`，按 Key 和 PID 检查本地重复登记。ProcessTable 核对已有行的来源。仅在 `ProcessTable::register()` 成功返回代次后，才为本进程、当前 Registry 和 Key 设置本地已登记标记。随后用表、Key 和代次创建 Reporter。登记本身不重置内存峰值、不启动 Timer，也不代替首拍。
- **一次运行一次成功登记。** 参数校验或登记失败不占用资格，调用方可修正输入后自行提交。成功后首拍失败、Reporter 释放、关闭或失效都不清除标记。fork 后按实际 PID 隔离本地状态。

#### 进程查询

| Registry 方法 | 返回内容 | 无记录时 |
| --- | --- | --- |
| `getProcess($processId)` | 已注册的 `AbstractProcess` 对象 | `null` |
| `getProcessList()` | 按 `processId` 索引的全部自定义进程对象 | `[]` |
| `getProcessInfo($processId)` | 指定 Key 的当前代运行信息数组 | `null` |
| `getProcessInfoList()` | 按 `processId` 索引的全部运行信息数组 | `[]` |

对象查询不创建原生句柄，也不启动进程。`$registry->getProcess('orders/0')` 返回业务对象，`$process->getSwooleProcess()` 才取得原生句柄。修改返回的对象列表不会增删 Registry 内的定义。

两个列表都遵循 PHP 原生数组键规则。纯数字字符串 ID 合法，例如 `"0"` 用作索引时会转为整数 `0`。运行信息中的 `processId` 保持字符串类型。Bridge、CLI 等自行决定传输或显示格式。

#### 单条运行信息字段

`getProcessInfoList()` 直接按 `processId` 索引，每项与 `getProcessInfo($processId)` 同形。以下为对外字段。内部校验所用的分组代次及来源标记不对外暴露。

| 字段 | 类型 | 取值 |
| --- | --- | --- |
| `processId` | `string` | 逻辑进程唯一 Key |
| `processName` | `string` | 登记名称，最多 256 字节 |
| `processGroup` | `string` | 业务分组，最多 128 字节 |
| `generation` | `int` | 本 Registry 内该 Key 最后成功登记的代次，从 1 开始 |
| `pid` | `int` | 最后登记的 PID，停报或退出后仍保留，不能据此判断存活 |
| `parentPid` | `?int` | 登记时的父 PID，不可得时为空 |
| `registeredAt` | `int` | 本代成功登记时刻 |
| `shutdownAt` | `?int` | 本代有效关闭通知时间，缺失时不能推断进程仍在运行 |
| `lastHeartbeatAt` | `?int` | 本代最后一次有效采样的时间 |
| `lastHeartbeatDelayMs` | `?int` | 最近两次实际采样之间超出固定 100 ms 周期的时间 |
| `maxHeartbeatDelayMs` | `?int` | 本代观测到的最大延迟 |
| `maxHeartbeatDelayAt` | `?int` | 本代首次观测到该最大延迟的时刻 |
| `memoryUsage` | `?int` | PHP 内存管理器当前保留的字节数，取 `memory_get_usage(true)` |
| `memoryPeakUsage` | `?int` | PHP 内存管理器保留的字节数峰值，取 `memory_get_peak_usage(true)` |

`At` 后缀表示 Unix 毫秒时间戳，`Ms` 后缀表示毫秒时长，内存以字节计。`registeredAt` 记录登记成功时刻，实际 fork 可能更早。未取得的可选值统一返回 `null`，数值 `0` 表示实际观测到零。内部空值编码见[第 5.2 节](#table-values)。运行时长、心跳年龄、逾期、是否存活和拉起频率由调用方判断。

查询不重复执行注册时的格式检查。超过 63 字节的 Key 直接返回 `null`，避免误读前缀相同的记录。原生读取抛出的异常向上传递。仅某组数据的代次失配时，将该组字段置空并保留有效身份，不能将不匹配的数据归给新代。调用方修改返回数组不会改变共享记录。

<a id="reporting"></a>

### 4.5 ProcessReporter

Reporter 只服务于一次成功登记，持有 ProcessTable、Key、固定代次和本地采样基线。登记 PID、名称和分组留在共享表中。Reporter 不保存进程类名、Registry 或 Timer，不负责调度、异常包装、退出判定和业务清理。

```text
final ProcessReporter
  public const HEARTBEAT_INTERVAL_MS = 100

  @internal public __construct(Internal\ProcessTable $table, string $processId, int $generation)
  public getGeneration(): int
  public heartBeat(): bool
  public shutdown(): void
```

| 方法 | 行为 |
| --- | --- |
| `getGeneration()` | 返回自身登记时固定的代次，不从共享表刷新。异步重载时，Registry 的 `getProcessInfo()` 可能已显示更新的代次 |
| `heartBeat()` | 自行读取时间和内存，按 `HEARTBEAT_INTERVAL_MS` 计算延迟，在本地维护回调基线和本代最大延迟，再向 ProcessTable 提交整组采样 |
| `shutdown()` | 先在本地停报，身份仍匹配时上报关闭时间。重复调用安全，不清理 Timer、不删行、不发信号 |

`heartBeat()` 提交成功返回 `true`。Reporter 已关闭、当前 PID 不符或表内身份失配时返回 `false`，调度方跳过创建或撤销对应 Timer。底层错误直接抛出，不转换为 `false`。写入期间若发生换代，查询仍按第 5 节校验样本归属。

**使用约定。** 禁止克隆、序列化或跨进程传递 Reporter。ProcessTable 统一核对进程归属，fork 后继承的 Reporter 不能替原进程上报或停报。对象释放不自动上报关闭。

#### 初始化与运行时故障

登记、心跳、关闭和查询遇到底层异常时直接向调用方传播。创建资源或写入明确返回失败时，以运行错误报告。查询没有匹配行的语义见第 4.8 节。组件不补登记、不自动重试或降级。自定义进程由 `AbstractProcess` 执行[第 3 节的异常流程](#process-errors)。原生 Worker 的异常交给宿主，保留原始类型。新 Worker 登记失败时，原行可能继续反映旧 Worker 的上报。

<a id="process-supervisor"></a>

### 4.6 ProcessSupervisor

专用 CLI 父进程构造 Supervisor 时传入 Registry。`getRegistry()` 返回同一实例。构造不关闭注册、不启动子进程、不创建共享表或额外的管理进程，也不安装信号处理器。守护进程化由宿主负责。

```text
ProcessSupervisor
  public __construct(ProcessRegistry $registry)
  public getRegistry(): ProcessRegistry
  public onProcessExit(?callable $callback): self

  public start(): void
  public wait(bool $blocking = true): bool
  public hasChildren(): bool
  public run(): void

  public startProcess(string $processId): int
  public stop(string $processId): bool
  public kill(string $processId): bool
  public restart(string $processId): bool
  public shutdown(): void

退出回调
  (AbstractProcess $process, int $pid, int $code, int $signal): bool
```

#### 运行入口与返回值

| 方法 | 何时返回 | 调用方如何使用 |
| --- | --- | --- |
| `start()` | 成功发起整批启动后返回，不等待子进程登记或就绪 | 只调用一次。随后由宿主驱动回收，见[示例 J](#example-j) |
| `wait()` 或 `wait(true)` | 阻塞等待。处理一个受管退出返回 `true`，集合为空或原生等待返回 `false` 时返回 `false` | 跳过未知 PID 后继续阻塞等待。是否重启不改变成功回收的返回值 |
| `wait(false)` | 非阻塞回收。跳过未知 PID，处理一个受管退出返回 `true`，集合为空或原生无结果时返回 `false` | 可连续调用至返回 `false`，再根据 `hasChildren()` 决定是否继续调度 |
| `hasChildren()` | 接管前返回 `false`，接管后仅监管父进程可以查询，其他进程调用抛出 `LogicException` | 只检查本地关系。已退出但尚未回收的子进程仍计入 |
| `run()` | 内部执行一次 `start()` 并持续阻塞回收，最后一个子进程回收且未再启动时正常返回 | 与手动 `start()` 二选一。见[示例 I](#example-i) |

`onProcessExit()` 返回当前 Supervisor。只保留一个同步回调，后一次设置覆盖前一次，传 `null` 清除。`$process` 是原定义，PID、退出码、信号来自本次回收。无管理请求时，只有回调明确返回 `true` 才再次启动。业务须避免在回调内重入 `wait()` 或手动启动当前 Key，组件不检查这两种调用。回收、异常及等待中断的处理见[第 8.4 节](#supervisor-exit)。

#### 按 Key 管理与整体关闭

| 方法 | 操作 | 成功结果 |
| --- | --- | --- |
| `startProcess($processId)` | 单独启动已注册且没有待回收子进程的定义 | 返回本次启动的新 PID |
| `stop($processId)` | 发送 `SIGTERM`，请求协作停止 | 受理后返回 `true`，回收后不拉起 |
| `kill($processId)` | 发送 `SIGKILL`，强制停止指定子进程 | 受理后返回 `true`，仍须回收，不拉起 |
| `restart($processId)` | 记录重启意图并请求旧进程协作退出 | 受理后返回 `true`，回收后再启动一次 |
| `shutdown()` | 取消重启，向仍需通知的受管子进程请求协作退出 | 发出通知后返回，宿主继续回收，可按需强杀指定目标 |

停止、强杀、重启和整体关闭均不等待退出。`stop()`、`kill()`、`restart()` 在没有对应的受管子进程时均返回 `false`。按 Key 操作的错误分类、冲突和重复请求见[第 8.6 节](#supervisor-control)。`ProcessReporter::shutdown()` 仅停报，`ProcessSupervisor::shutdown()` 才发起整体关闭。

#### 父进程本地数据

```text
@internal enum Internal\ProcessIntent
  case RESTART
  case STOP
  case KILL

ProcessSupervisor
  private request(string $id, ProcessIntent $intent): bool
```

`ProcessIntent` 是纯枚举，不携带字符串值。`stop()`、`kill()` 和 `restart()` 传入对应的枚举项。请求优先级、信号发送和回收后的重启决策仍由 Supervisor 处理，业务无需接触枚举。

| 数据 | 用途 |
| --- | --- |
| 监管父进程 PID | 首次整体启动关闭注册后记录。接管后查询 `hasChildren()`、控制和回收时与当前实际 PID 核对 |
| Key 到子进程的索引 | 保存 `pid: int` 和 `intent: ?ProcessIntent`。新 PID 的意图为 `null`，表示没有显式管理请求 |
| PID 到 Key 的索引 | 将原生退出结果关联到原定义。完成回收时同步移除两个索引中的旧关系 |
| 退出回调与整体关闭标记 | 保存当前唯一回调，关闭后阻止任何新启动 |

本地状态不复制配置、Reporter 或心跳数据，也不承担退出历史统计。进程定义来自 Registry，原生句柄由进程对象提供。批量和单独启动共用 `launch()`。它只检查原生 `start()` 的返回值是否严格等于 `false`，成功时直接用返回的 PID 建立双向索引，不另查类型和范围。`request()` 按本地管理意图决定是否发送信号。

<a id="process-exception"></a>

### 4.7 Exception\ProcessException

只有自定义子进程的异常分发流程构造 `EasySwoole\Process\Exception\ProcessException`。构造时从配置读取 ID、名称、分组，从实际进程对象取得类名，并通过 `getmypid()` 取得当前 PID。异常属性只保存身份值，不额外持有配置、进程对象、Registry 或句柄。

```text
Exception\ProcessException extends \RuntimeException
  public __construct(AbstractProcess $process, Throwable $previous)
  public getProcessId(): string
  public getProcessName(): string
  public getProcessGroup(): string
  public getProcessClass(): string
  public getPid(): int
```

Pipe 配置、Server 挂载、独立启动、信号发送和 `ProcessException` 的异常消息统一使用 `get_debug_type()` 显示类型。匿名进程和匿名异常的原始类名含有 NUL，可能截断日志。显示时保留 `@anonymous`，省略文件位置。`getProcessClass()` 仍返回 `$process::class`。

`getMessage()` 首行依次输出带标签的 ID、名称、分组、方括号内的进程类型和带标签的 PID。名称或分组为空时保留 `[Name:]` 或 `[Group:]`。下一行输出原始异常类型及消息。消息不推断进程是否已经退出。`getPrevious()` 返回原始异常对象，`getCode()` 与原始异常的错误码值和类型一致。已有 `ProcessException` 从钩子抛出时原样传播，见[第 3.3 节](#process-errors)。

```text
Process [ID:orders/1] [Name:order-consumer] [Group:orders] [App\OrderConsumer] [PID:10246]
RedisException: Connection refused
```

父类构造器的 `code` 参数只接受整数。`ProcessException` 先将 `message` 和 `previous` 传给父类构造器，再将 `$previous->getCode()` 直接赋给继承的 `$this->code`。字符串错误码（如 `"HY000"` 和 `"00042"`）保留原值及前导零，无需额外的 Getter。

**其他接口的异常归属**

| 发生位置 | 对调用方的行为 |
| --- | --- |
| `setPipeType()` 传入非 `PipeType` 值 | PHP `TypeError` |
| 注册或登记的字段超长、名称或分组缺失、非法登记 Key、Pipe 组合冲突、非正容量、`startProcess()` 指定未知 Key | `InvalidArgumentException` |
| 重复注册或登记、归属或来源冲突、注册关闭后追加定义、重复关闭注册、无监管权、旧进程尚未回收时重复启动或整体关闭后启动 | `LogicException` |
| 原生句柄创建、Server 挂载、独立启动、信号发送或表操作明确失败且没有原始异常 | `RuntimeException`。能定位到定义时在消息中写明操作、Key、类名和失败原因 |
| `run()` 中阻塞等待未取得结果且本地仍有子进程 | `RuntimeException`。保留待回收关系，调用方决定如何继续监管 |
| 底层调用直接抛出异常、父进程退出回调抛出异常 | 原对象向调用方传播，父进程不调用子进程钩子 |
| 原生 Worker 的登记、心跳、停报 | 上述 PHP 异常或原始底层异常交给宿主，组件不包装 |

例如 Server 挂载返回 `false` 时，异常消息可写为 `Failed to attach process [orders/1] [App\OrderConsumer] to Swoole Server.` 子进程内未捕获的异常不会自动传回父进程，退出通知仍以原生回收结果为准。

<a id="internals"></a>

### 4.8 包内登记参数、共享表与校验

`ProcessRegistration` 仅用于一次登记。Registry 和 ProcessTable 均不保存该对象。来源通过 `ProcessSource` 指定，写表时取枚举的整数值。Registry 在 fork 前创建 ProcessTable，原生表由该类独占。业务通过 Registry 查询，通过 Reporter 上报和停报。

```text
@internal enum Internal\ProcessSource: int
  case CUSTOM = 1
  case NATIVE = 2

@internal final readonly Internal\ProcessRegistration
  public __construct(
    public string $processId,
    public string $processName,
    public string $processGroup,
    public int $pid,
    public ProcessSource $source
  )

@internal final Internal\ProcessTable
  public __construct(int $capacity)
  public register(ProcessRegistration $registration): int
  public heartBeat(string $processId, int $generation, array $sample): bool
  public shutdown(string $processId, int $generation, int $atMs): void
  public exists(string $processId): bool
  public get(string $processId): ?array
  public all(): array

@internal final Internal\Validation
  public const ID_BYTES = 63
  public const NAME_BYTES = 256
  public const GROUP_BYTES = 128

  public static id(string $id): void
  public static nameAndGroup(string $id, string $name, string $group): void
```

**输入校验。** `Validation::id()` 检查 Key 的字节上限、空白和 NUL。`Validation::nameAndGroup()` 检查名称与分组的必填和字节上限，`$id` 仅用于定位错误。配置构造、注册定义和运行时登记的检查时机见[第 8.1 节](#registry-runtime)。

**共享表的读取和写入。**

- `exists()` 供 `addProcess()` 判断 Key 是否已被占用。`register()`、`get()` 和 `matches()` 统一通过 `read()` 读取单行。`read()` 只调用一次 `Swoole\Table::get()`，将原生的 `false` 转为 `null`。`register()` 在已有行的来源与本次登记一致时递增代次、重置采样与关闭通知。首次登记的代次为 1。外部不得指定代次。
- ProcessTable 信任登记入口提交的身份数据。登记、查询和上报均不对已有行做完整性检查。
- **写入归属检查。** `heartBeat()` 与 `shutdown()` 共用 `matches()`。按 Key 读一行，固定代次与实际 PID 匹配就只写入各自的字段，不复查其他登记字段。代次或 PID 不符时，心跳返回 `false`，停报跳过写入。已登记行缺失或写入失败时抛出异常。
- **对外查询。** `get()` 和 `all()` 通过 `export()` 对同一行内的心跳与关闭通知分别核对代次，按[第 4.4 节](#process-registry)转换空值。存储与换代见[第 5 节](#single-table)。

<a id="socket-api"></a>

### 4.9 Socket · Unix 与 TCP 服务

五个类均在 `EasySwoole\Process\Socket` 下。两种配置各自直接继承 `ProcessConfig`，独立维护监听队列长度和连接分发选项。监听地址 `socketFile`、`host` 和 `port` 在构造时确定，仅提供 Getter。以下只列新增或覆盖的方法，其余见 4.2 和 4.3。

```text
UnixProcessConfig extends ProcessConfig
  public __construct(string $socketFile, ?string $processId = null)
  public getSocketFile(): string
  public setBacklog(int $backlog): static
  public getBacklog(): int
  public setAsyncCallback(bool $enabled): static
  public isAsyncCallback(): bool

TcpProcessConfig extends ProcessConfig
  public __construct(string $host, int $port, ?string $processId = null)
  public getHost(): string
  public getPort(): int
  public setReusePort(bool $enabled): static
  public isReusePort(): bool
  public setBacklog(int $backlog): static
  public getBacklog(): int
  public setAsyncCallback(bool $enabled): static
  public isAsyncCallback(): bool

@internal abstract AbstractSocketProcess extends AbstractProcess
  @internal final protected invokeRun(): bool
  protected listen(Socket $server, int $backlog): void
  protected acceptLoop(bool $asyncCallback): void
  protected handleConnection(Socket $client): void
  protected getSocketServer(): ?Socket
  protected closeSocketServer(): void
  protected onListenReady(): void
  protected abstract onAccept(Socket $client): void
  protected onShutDown(): void
  @internal protected socketError(string $operation, Socket $socket): RuntimeException

abstract AbstractUnixProcess extends AbstractSocketProcess
  public __construct(UnixProcessConfig $config)
  public getConfig(): UnixProcessConfig
  protected createSocket(): Socket
  protected run(mixed $arg): void

abstract AbstractTcpProcess extends AbstractSocketProcess
  public __construct(TcpProcessConfig $config)
  public getConfig(): TcpProcessConfig
  protected createSocket(): Socket
  protected run(mixed $arg): void
```

两种配置都继承 `ProcessConfig::setEnableCoroutine()`，`enableCoroutine` 默认为 `true`。TCP 和 Unix 服务都依赖协程。业务须保持协程开启，组件不检查或修正该设置。违规关闭的后果由业务承担。

`backlog` 默认 2048。调用者保证 `host`、`port`、`socketFile` 和 `backlog` 适合运行环境。组件不额外验证地址格式、端口范围、路径长度或 backlog 取值，也不修正输入。实际设置、绑定和监听失败按第 3.3 节处理。

`asyncCallback` 只决定 `onAccept()` 的执行方式。

| `asyncCallback` | 连接分发 |
| --- | --- |
| `true`（默认） | 每个连接创建独立协程执行 `onAccept()`，监听协程继续接收连接 |
| `false` | 在监听协程内串行执行 `onAccept()`，本次返回后再接收下一个连接 |

- `run()` 可重写。需要基类监听时，子类自行调用 `parent::run($arg)`。监听成功后触发 `onListenReady()`，交付客户端时调用 `onAccept($client)`。业务覆盖关闭钩子时必须调用 `parent::onShutDown()`，基类不另设补救钩子。
- `getSocketServer(): ?Socket` 直接返回当前持有的 `Swoole\Coroutine\Socket` 引用。监听尚未建立、建立失败或引用已清空时返回 `null`，由业务自行判断。父类清理时先保存局部引用并清空监听属性，再关闭原 Socket。TCP 使用 `port = 0` 时，用 `getsockname()` 读取实际端口。`getConfig()->getPort()` 仍返回构造值。`reusePort` 默认开启，调用 `setReusePort(false)` 可关闭。
- Unix 路径必须由调用方保证独占，文件权限由业务管理。绑定、清理与异常约定见[第 9 节](#socket-lifecycle)。

<a id="examples"></a>

### 4.10 调用示例与前置条件

以下片段展示冻结接口的使用方式，假设已加载 Composer 自动加载器。除明确引用另一示例外，各示例独立阅读。基础示例展示常规接入。高级示例分别展示 Socket、原生句柄、Pipe、独立监管与业务控制的退出策略。

| 类别 | 示例 | 调用位置与前置条件 |
| --- | --- | --- |
| 基础 | [A · 单个进程](#example-a) | 独立 PHP 入口，父进程自行启动和回收 |
| 基础 | [B · 框架挂载](#example-b) | 主框架提供单例、已创建的 Server 和业务组件 |
| 基础 | [C · 原生 Worker](#example-c) | 宿主 Worker 事件处理器，复用 B 的 Registry |
| 基础 | [D · 运行查询](#example-d) | Bridge 请求处理器持有 Registry 和响应对象 |
| 基础 | [E · 同类多实例](#example-e) | 父进程注册业务提供的 `OrderConsumer` |
| 基础 | [F · 空闲常驻](#example-f) | Server 启动前注册空入口进程 |
| 高级 | [G · Socket 服务](#example-g) | 业务提供服务子类、Registry 及独占 Unix 路径。读取动态端口 |
| 高级 | [H · 提前取得句柄与 Pipe 通信](#example-h) | 独立的 Server 示例，Worker 向已注册的自定义进程发送数据报 |
| 高级 | [I · 组合运行与退出策略](#example-i) | 专用父进程调用 `run()`，区分常驻消费者和一次性导入任务 |
| 高级 | [J · 手动回收与单独启动](#example-j) | 专用父进程接管一个消费者，演示停止、恢复与显式重启 |
| 高级 | [K · 非阻塞回收与强制停止](#example-k) | 宿主自行调度回收，按业务期限对指定 Key 发起强制停止 |

#### 基础调用

<a id="example-a"></a>

##### 示例 A · 脱离 Registry 使用，延迟任务完成后自然退出

```php
use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessConfig;

final class ReportProcess extends AbstractProcess
{
    protected function run(mixed $arg): void
    {
        \Swoole\Timer::after(100, static function () use ($arg) {
            echo $arg, PHP_EOL;
        });
        // 入口在这里返回。延迟任务仍应执行。
    }
}

$config = (new ProcessConfig())
    ->setProcessName('daily-report')
    ->setProcessGroup('reports')
    ->setArg('report finished');

$worker = new ReportProcess($config);
$process = $worker->getSwooleProcess();
$pid = $process->start();
if ($pid === false) {
    throw new RuntimeException('无法启动报表进程');
}
$exit = Swoole\Process::wait(true);
```

此例未使用 Registry，没有自动心跳和 Pipe 监听。在默认信号等待配置下，延迟任务完成后可自然退出。`Timer::after()` 内的业务回调异常以及父进程直接调用原生 `start()` 的结果由业务处理。

<a id="example-b"></a>

##### 示例 B · Task 提交定义，主框架统一挂载

以下展示框架启动流程。`FrameworkProcessRegistry` 代表主框架提供的单例入口，返回同一份 `EasySwoole\Process\ProcessRegistry`。`$server` 由宿主创建。`OrderConsumer` 是业务提供的 `AbstractProcess` 子类。组件名为宿主导入的类名，`attach()` 是各组件提供的示例接入方法。

```php
use EasySwoole\Process\ProcessConfig;

$registry = FrameworkProcessRegistry::getInstance();

Task::getInstance()->attach($registry);
Crontab::getInstance()->attach($registry);
Rpc::getInstance()->attach($registry);
FastCache::getInstance()->attach($registry);
Bridge::getInstance()->attach($registry);

$config = (new ProcessConfig(processId: 'orders/0'))
    ->setProcessName('order-consumer-0')
    ->setProcessGroup('orders');
$registry->addProcess(new OrderConsumer($config));

// 主框架还需在 start 前接好示例 C 的原生 Worker 回调。
$registry->attachToServer($server);
$server->start();
```

| 调用 | 负责的动作 | 完成后的结果 |
| --- | --- | --- |
| `Task::getInstance()->attach($registry)` | Task 根据自己的配置创建业务进程，每个进程使用独立 Config，逐个调用 `$registry->addProcess(...)` | 定义已加入集合，尚无运行记录 |
| `$registry->attachToServer($server)` | Registry 先关闭注册，逐个取得句柄并调用 `$server->addProcess(...)` | Server 已接收定义，尚未由此启动进程 |
| `$server->start()` | 主框架启动 Server。自定义进程入口自行登记，原生 Worker 通过示例 C 登记 | 运行记录随各进程成功登记陆续出现 |

常规接入无需手动获取原生句柄。挂载失败时，异常会中断此例的调用流程，宿主不会执行下一行的 `$server->start()`。先前提交可能已经生效，定义注册仍然关闭。需要预先取得句柄的用法见[示例 H](#example-h)。

**以 `OrderConsumer` 的停机为例。** 业务在 `onShutDown()` 将自己的接单标记设为关闭。若等待资源已初始化且当前环境允许，就唤醒取单操作。循环恢复后不再取新订单，处理完已接收的订单后释放连接。即使停机早于 `run()` 或通知重复到达，也不依赖未初始化的资源。

组件的 `attach(ProcessRegistry $registry)` 只依赖进程包。组件自己决定进程数量、参数、名称及分组，保留自己的调度与服务发现逻辑。组件不另建 Registry，也不自行启动进程、调用 `attachToServer()` 或 `$server->addProcess()`。同一组件实例对同一 Registry 重复接入时应在组件侧识别，避免再次生成一批随机 Key。Registry 仍按 Key 拒绝重复定义。

独立创建并直接挂载到 Server 的进程只有在主动登记后才会出现在运行信息列表中。同一个进程不能重复挂载。

<a id="example-c"></a>

##### 示例 C · 原生 Worker 与示例 B 共用 Registry

以下片段分别放在宿主 Worker 事件处理类的启动和退出回调中。宿主自行管理 Timer，按 Reporter 的固定周期调度。此例使用示例 B 的 Registry，在用户初始化之前立即采样。`$this->timerId` 和 `$this->reporter` 为当前 Worker 的本地属性，初值为 `null`。

```php
// WorkerStart
// 本例选择从 Worker 入口统计峰值，宿主已有统计周期时可省略。
memory_reset_peak_usage();
$reporter = $this->registry->registerCurrent(
    processId: "worker/{$workerId}",
    processName: "App.Worker.{$workerId}",
    processGroup: 'workers',
);
$this->reporter = $reporter;
$generation = $reporter->getGeneration();  // 当前 Worker 自身的代次，可用于日志

if ($reporter->heartBeat()) {
    $this->timerId = \Swoole\Timer::tick(
        \EasySwoole\Process\ProcessReporter::HEARTBEAT_INTERVAL_MS,
        function (int $id) use ($reporter) {
            if (!$reporter->heartBeat()) {
                \Swoole\Timer::clear($id);
                $this->timerId = null;
            }
        }
    );
}
```

退出回调单独执行。`WorkerStop` 可复用同一段收尾逻辑。

```php
// WorkerExit
if ($this->timerId !== null) {
    \Swoole\Timer::clear($this->timerId);
    $this->timerId = null;
}
$this->reporter?->shutdown();
```

宿主自行处理登记、上报和停报的原始异常，不经过自定义进程的 `onException()` 或 `ProcessException`。示例只展示正常调用。Timer 创建结果、业务初始化异常、重复退出事件和排队回调由宿主处理。首拍失配跳过 Timer，继续业务初始化。周期失配只撤销旧定时器，不重新登记。仅需登记身份的原生 Worker 可不安排采样，心跳字段保持为空。

<a id="example-d"></a>

##### 示例 D · Bridge 和命令行

Bridge 收到查询请求后，从当前 Registry 取得运行信息列表。下例的响应对象接受 PHP 数组，序列化由 Bridge 负责。

```php
$responsePackage->setArgs($registry->getProcessInfoList());
```

CLI 遍历列表时用每一行的字符串 `processId` 识别进程。即使数组键 `0` 来自 ID `"0"`，也能取得原始 ID。名称和分组保留登记值，失配的心跳和内存显示为不可用。查询失败时由 Bridge 按自身错误协议报告，不能向 CLI 返回空列表表示成功。

假设示例 C 中的 Worker 首次登记后发生重载。旧 Worker 的 `getGeneration()` 仍返回 `1`，同一 Registry 查询 `worker/0` 已返回第 `2` 代。下表摘取单条结果中的部分原始字段。`orders/1` 有关闭通知，仍保留登记时的 PID。

| processId | processGroup | generation | pid | registeredAt | lastHeartbeatAt | shutdownAt |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| worker/0 | workers | 2 | 67487 | 1798070400000 | 1798070403000 | null |
| orders/1 | orders | 1 | 67530 | 1798070400000 | 1798070402000 | 1798070402500 |

<a id="example-e"></a>

##### 示例 E · 同一进程类注册三次

例如用同一个 `OrderConsumer` 类启动三个消费者。每次创建独立对象，允许使用相同的展示名称，也可以通过 `arg` 传入各自的业务参数。

```php
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;

$registry = new ProcessRegistry();
for ($i = 0; $i < 3; $i++) {
    $config = (new ProcessConfig(processId: "orders/{$i}"))
        ->setProcessName('order-consumer')
        ->setProcessGroup('orders')
        ->setArg(['index' => $i]);
    $registry->addProcess(new OrderConsumer($config));
}

$second = $registry->getProcess('orders/1');
$key = $second->getConfig()->getProcessId();
```

`getProcessList()` 返回三个定义。第二个消费者的 Key 为 `orders/1`。首次成功登记前，`getProcessInfo($key)` 返回 `null`。挂载仍由 Registry 统一完成。

<a id="example-f"></a>

##### 示例 F · 注册空入口进程，验证空闲常驻

```php
use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;

final class IdleProcess extends AbstractProcess
{
    protected function run(mixed $arg): void {}
}

$registry = new ProcessRegistry();
$config = (new ProcessConfig(processId: 'idle/0'))
    ->setProcessName('idle-worker')
    ->setProcessGroup('maintenance');
$registry->addProcess(new IdleProcess($config));
$registry->attachToServer($server);
$server->start();
```

在同一服务的查询回调中读取 `$registry->getProcessInfo('idle/0')`。正常空闲期间，PID 和代次保持不变，`lastHeartbeatAt` 随 100 ms 心跳更新。无需创建 Pipe，也无需在业务入口调用等待方法。

#### 高级调用

<a id="example-g"></a>

##### 示例 G · Unix 路径与 TCP 动态端口

业务提供 `LocalTaskProcess` 和 `ApiProcess`，分别继承 `AbstractUnixProcess` 和 `AbstractTcpProcess`，实现共同基类声明的 `onAccept()`。两者沿用各自父类的 `run()` 即可启动监听。`$runtimeDir` 由应用管理，`tasks.sock` 只供这个逻辑进程使用。

```php
use EasySwoole\Process\Socket\UnixProcessConfig;
use EasySwoole\Process\Socket\TcpProcessConfig;

$local = (new UnixProcessConfig($runtimeDir . '/tasks.sock', processId: 'tasks/0'))
    ->setProcessName('local-task')
    ->setProcessGroup('task')
    ->setBacklog(512)
    ->setAsyncCallback(false);
$registry->addProcess(new LocalTaskProcess($local));

$tcp = (new TcpProcessConfig('127.0.0.1', 0, processId: 'api/0'))
    ->setProcessName('api-server')
    ->setProcessGroup('api')
    ->setReusePort(false);
$registry->addProcess(new ApiProcess($tcp));
```

注册定义时还没有实际端口。下面摘录 `ApiProcess` 的业务钩子。进入 `onListenReady()` 时监听已经建立。如果业务协程挂起期间发生停机，恢复后 `getSocketServer()` 可能返回 `null`。示例只在取得地址后记录端口。

```php
protected function onListenReady(): void
{
    $address = $this->getSocketServer()?->getsockname();
    if (is_array($address)) {
        error_log('TCP listening on port ' . $address['port']);
    }
}
```

若多个 TCP 进程要共同监听 `127.0.0.1:9502`，应为每个进程指定不同的 ID、相同的固定端口，并保留默认的 `reusePort = true`。每个进程各自请求端口 `0` 无法约定同一个端口。

<a id="example-h"></a>

##### 示例 H · 提前取得原生句柄，Worker 通过 Pipe 发送消息

此例使用独立的 `$server` 和 `$registry`，宿主尚未绑定 `WorkerStart`。第 0 个 Worker 启动时发送一条短数据报。先完成配置，再把原生句柄交给发送方，Registry 挂载时使用同一个对象。

```php
use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\PipeType;
use EasySwoole\Process\ProcessConfig;

final class MessageProcess extends AbstractProcess
{
    protected function run(mixed $arg): void {}

    protected function onPipeReadable(\Swoole\Process $process): void
    {
        $message = $process->read();
        if ($message !== false) {
            echo $message, PHP_EOL;
        }
    }
}

$config = (new ProcessConfig(processId: 'messages/0'))
    ->setProcessName('message-reader')
    ->setProcessGroup('messages')
    ->setPipeType(PipeType::DGRAM)
    ->setEnablePipeEvent(true);

$reader = new MessageProcess($config);
$handle = $reader->getSwooleProcess();
$server->on('WorkerStart', static function (\Swoole\Server $server, int $workerId) use ($handle) {
    if ($workerId === 0) {
        $handle->write('worker 0 started');
    }
});

$registry->addProcess($reader);
$registry->attachToServer($server);
$server->start();
```

基类在 `run()` 前安装可读监听，业务自行读写并处理收发结果。写入成功不代表对端已消费。若收件方需要自行注册、替换和撤销监听，省略 `setEnablePipeEvent(true)`，由业务管理整个事件生命周期。若改用 STREAM，业务负责分帧和 EOF。

**另一种用途是重定向标准流。** 下面是独立配置，和上面的数据报监听分开使用。

```php
use EasySwoole\Process\PipeType;
use EasySwoole\Process\ProcessConfig;

$stdio = (new ProcessConfig(processId: 'filter/0'))
    ->setProcessName('text-filter')
    ->setProcessGroup('filters')
    ->setRedirectStdinStdout(true)
    ->setPipeType(PipeType::STREAM);
```

这两个 Setter 的顺序可以交换。在注册和首次获取句柄之前，若要切换为事件读取，可调用 `$stdio->setRedirectStdinStdout(false)->setEnablePipeEvent(true)`。已显式选择的 STREAM 保持不变。

<a id="example-i"></a>

##### 示例 I · 独立运行，区分常驻消费者与一次性任务

专用父进程中，业务提供两个 `AbstractProcess` 子类。`OrderConsumer` 常驻消费，`ImportProcess` 完成导入后自行清理并主动退出。两者都由基类调度心跳，仅从 `run()` 返回会继续常驻。下面的退出回调允许消费者最多再启动一次，导入进程退出后不再启动。

```php
use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessSupervisor;

$registry = new ProcessRegistry();
$consumer = (new ProcessConfig(processId: 'orders/0'))
    ->setProcessName('order-consumer')
    ->setProcessGroup('orders');
$registry->addProcess(new OrderConsumer($consumer));

$import = (new ProcessConfig(processId: 'import/0'))
    ->setProcessName('daily-import')
    ->setProcessGroup('imports');
$registry->addProcess(new ImportProcess($import));

$supervisor = new ProcessSupervisor($registry);
$mayRestart = true;
$supervisor->onProcessExit(
    static function (AbstractProcess $process, int $pid, int $code, int $signal) use (&$mayRestart): bool {
        $key = $process->getConfig()->getProcessId();
        error_log("[$key] pid=$pid code=$code signal=$signal");

        if ($key !== 'orders/0' || !$mayRestart) {
            return false;
        }
        $mayRestart = false;
        return true;
    }
);
$supervisor->run();  // 内部执行一次 start()，随后阻塞回收至没有待回收的子进程
```

`$mayRestart` 由父进程中的业务回调维护，仅为示例策略。组件没有内置次数限制。再次调用 `onProcessExit($callback)` 会覆盖回调，传 `null` 清除。主动停止、强杀或整体关闭后，即使回调返回 `true` 也不再拉起。`run()` 不接管父进程信号，需要由宿主接收停机请求时见[示例 K](#example-k)。

再次启动消费者时，原定义、原生句柄和 Pipe 保持不变，登记成功后代次递增。若消费者在登记前退出，回调仍能拿到实际 PID。`$supervisor->getRegistry()` 返回原有 Registry，观察者可调用 `getProcessInfoList()`，查询结果不参与监管。

<a id="example-j"></a>

##### 示例 J · 手动回收、恢复和显式重启

专用父进程只注册了 `orders/0`，消费者可响应 SIGTERM 并完成清理。业务选择 `start()` 后自行等待，未设置自动拉起回调。以下演示正常路径，三个片段在同一父进程的不同业务时刻执行。

```php
use EasySwoole\Process\ProcessSupervisor;

$supervisor = new ProcessSupervisor($registry);
$supervisor->start();

// 进入维护期，通知消费者停止
$supervisor->stop('orders/0');
if (!$supervisor->wait() && $supervisor->hasChildren()) {
    throw new RuntimeException('尚未取得消费者的退出结果');
}
```

此例只有一个子进程。回收完成后，定义仍在，原生句柄仍可用。多进程场景中 `wait()` 可能先回收到其他受管子进程，应通过退出回调中的 Key 识别目标。

```php
// 维护结束，恢复已经回收的定义
$newPid = $supervisor->startProcess('orders/0');
```

`startProcess()` 直接返回新 PID。若该 Key 仍有进程在运行，应使用 `restart()` 请求换代。

```php
// 后续业务要求重新加载消费者
$supervisor->restart('orders/0');
if (!$supervisor->wait() && $supervisor->hasChildren()) {
    throw new RuntimeException('旧进程仍待回收');
}
```

显式重启在回收旧进程后完成一次启动，随后继续由宿主驱动 `wait()`。此时不能再调用 `run()` 或整体 `start()`。若多个进程首次启动时只成功了一部分，也可按 Key 用 `startProcess()` 补齐未启动的定义。

<a id="example-k"></a>

##### 示例 K · 宿主驱动非阻塞回收与关闭超时处理

此例独立于示例 I、J。宿主的异步停机回调只记录请求。专用父进程在允许 fork 的上下文中串行调用 `$poll()`，每次等待前检查请求。业务负责计时、决定哪些 Key 已超时，以及处理抛出的异常。

```php
use EasySwoole\Process\ProcessSupervisor;

$supervisor = new ProcessSupervisor($registry);
$supervisor->start();

$shutdownRequested = false;
$requestShutdown = static function () use (&$shutdownRequested): void {
    $shutdownRequested = true;
};

$poll = static function (array $expiredIds = []) use ($supervisor, &$shutdownRequested): bool {
    do {
        if ($shutdownRequested) {
            $shutdownRequested = false;
            $supervisor->shutdown();
        }
    } while ($supervisor->wait(false));
    foreach ($expiredIds as $processId) {
        $supervisor->kill($processId);
    }
    return $supervisor->hasChildren();
};
```

| 宿主收到的事件 | 调用 | 含义 |
| --- | --- | --- |
| 常规调度 | `$poll()` | 本轮没有退出结果时结束轮询。本地仍有子进程时返回 `true` |
| 整体停机请求 | `$requestShutdown()` | 只设置标记。主循环下一次检查时调用 `shutdown()`，禁止后续启动并继续回收 |
| 业务判定 `orders/0` 超时 | `$poll(['orders/0'])` | 先回收已经退出的子进程。目标仍待回收时才对它请求强杀 |
| 后续调度 | `$poll()` | 继续回收，包括被强杀的子进程。整体关闭期间返回 `false` 时结束监管 |

例如还有其他受管进程运行，原生等待依次取得未知 PID、受管 PID 和 `false`，第一次 `wait(false)` 跳过未知 PID 并处理受管退出，返回 `true`。第二次返回 `false`，本轮回收结束。

`$expiredIds` 只在整体关闭期间传入，且只包含已注册的 Key。`kill()` 发送成功不会立即移除子进程。宿主按自己的调度节奏调用 `$poll`，避免在外层无间隔空转。

<a id="single-table"></a>

## 5. 一张表，一个 Key，一次运行一个代次

### 5.1 启动时强制换代

Registry 在 fork 前创建一张 `Swoole\Table`。`processId` 是唯一行键，`generation` 只在这个 Registry 的生命周期内有意义。更换 Registry 时由宿主重建比较基线。组件不引入文件锁、额外共享表或独立计数器。

**同一 Key 的启动登记由运行方串行安排，旧代心跳可与新代登记并发。** 不同 Key 可以任意顺序启动。独立运行时只有在父进程回收上一代并决定再次启动后，新一代才可能登记。Server 接入在每次进程入口同步登记。若宿主让两个新进程同时争抢同一 Key，两者可能读到相同的旧代次，组件不保证分配出不同代次。要并行运行两个业务进程，应使用两份配置和两个 Key。

| 步骤 | 负责方及行为 |
| --- | --- |
| 准备 | Registry 读取已绑定配置或校验原生登记参数，填入实际 PID 与来源，构造 `ProcessRegistration` 并检查本地重复登记。原生登记还要排除自定义定义占用的 Key |
| 读取 | ProcessTable 按 Key 读取目标行。已有行时核对来源，不允许原生进程与自定义进程互相接管 |
| 生成代次 | 首次登记取 1，后续合法登记取原代次加 1。无需探测旧 PID，也不比较 PID 大小 |
| 写入 | 一次 `set()` 更新代次、PID、`registeredAt` 等登记字段，重置心跳与关闭通知。只有登记可以创建行或修改身份 |
| 本地标记与返回 | `ProcessTable::register()` 成功返回代次后，Registry 才写入当前进程的本地标记，随后创建并返回 Reporter。自定义进程立即首拍，原生 Worker 由宿主安排 |

例如 `orders/1` 第一次登记返回第 1 代，被强杀并重新拉起后返回第 2 代。第 1 代 Reporter 的身份固定为 1。即使旧进程在异步重载时仍存活，它也不能改用 2 上报或再次登记。即便操作系统复用了原 PID，这条规则仍然成立。

<a id="table-values"></a>

### 5.2 同一行内的字段归属与空值

除登记外，每个写入者只能修改自己负责的字段。ProcessTable 写入前按 Key 读取登记行，将 Reporter 的固定代次与 `getmypid()` 取得的实际 PID 同登记行核对。对外查询只返回第 4.4 节的字段。

| 字段组 | 表内数据 | 写入约定 |
| --- | --- | --- |
| 登记身份 | 代次、PID、父 PID、`registeredAt`、名称、分组、内部登记来源 | 只有登记可写。来源由入口确定，不取决于业务分组 |
| 心跳采样 | `heartbeatGeneration`、采样时间、最近与最大延迟、最大值发生时间、内存 | 登记时归属代次置 0。每拍用一次 `set()` 提交本地固定代次和完整的六个采样字段，禁止回写整行。字段值为 `null` 时写入 `-1`，缺少字段时保留 PHP 原生警告 |
| 关闭通知 | `shutdownGeneration`、`shutdownAt` | 登记时归属代次置 0。关闭时只写通知时间与原代次，保持登记 PID |

时间基线由 Reporter 在进程内维护。共享表只保留当前一行，不保留历代记录。

**存储与查询的转换只在 ProcessTable 进行。** 登记新代时一次写入身份及其可选字段，同时重置旧代的采样和关闭组。读取时先核对各组代次，再转换有效组中的空值。单条与列表查询使用同一规则。

| 字段 | 表内空值或初值 | 对外查询 |
| --- | --- | --- |
| `parentPid`、`shutdownAt` | `-1` | 未取得时返回 `null` |
| `lastHeartbeatAt`、`lastHeartbeatDelayMs`、`maxHeartbeatDelayMs`、`maxHeartbeatDelayAt` | `-1` | 尚无样本时均为 `null`。首拍已有采样时间，延迟及最大值发生时间仍为 `null` |
| `memoryUsage`、`memoryPeakUsage` | `-1` | 未采样时返回 `null`，实测为零则返回 `0` |
| `processName`、`processGroup` | 无空值编码 | 登记时必填，原样返回字符串 |
| `heartbeatGeneration`、`shutdownGeneration` | `0` 表示本代尚无对应上报 | 标记不对外返回。为零或与登记代次不符时，对应组的公开字段全部为 `null` |

可空整数列使用能存放 `-1` 和真实值的有符号类型。Unix 毫秒时间戳、延迟及内存字节数使用 64 位整数。真实的 `0` 不转换为空值。有效登记的 `generation` 从 1 开始。字符串列按名称 256 字节、分组 128 字节预留。

**写前核对用于尽早停报，读时校验用于识别迟到的数据。** 每组的代次必须与该组内容一起写入。使用上报者原来持有的代次，禁止拿刚读到的表内代次给旧数据重新标号。Swoole 6.2.4 支持[只更新指定列](https://github.com/swoole/swoole-src/blob/v6.2.4/ext-src/swoole_table.cc#L267-L343)，但不会把先前的 `get()` 与后续 `set()` 合成一次原子条件更新。

### 5.3 两个 Worker 同时发心跳

在 `SWOOLE_PROCESS` 模式下，Swoole Manager 通常在回收 `Server::addProcess()` 的自定义进程后补拉。原生 Worker 异步重载时，Swoole Manager 收到停止接单消息就可以拉起接替者，旧 Worker 继续处理在途任务。参见 Swoole 6.2.4 的[异步重载路径](https://github.com/swoole/swoole-src/blob/v6.2.4/src/server/manager.cc#L162-L254)和[退出后的重新拉起路径](https://github.com/swoole/swoole-src/blob/v6.2.4/src/server/manager.cc#L385-L411)。两类进程使用相同的换代规则。

常规情况下，旧 Worker 的最后一拍要么先于换代写完并被新登记重置，要么在检查时发现代次变化，直接停止自己的 Timer。下面是必须额外覆盖的一种交错情况。

| 时刻 | `worker/0` 发生的事 | 登记代次 | 心跳代次 | 查询结果 |
| --- | --- | ---: | ---: | --- |
| T1 | A 已通过写前校验，在写入前被暂停 | 1 | 1 | A 的上一拍有效 |
| T2 | B 完成登记，启用心跳 | 2 | 0 | PID 为 B，首拍尚未写入 |
| T3 | B 写入第一拍 | 2 | 2 | B 的样本有效 |
| T4 | A 恢复，写入携带代次 1 的旧采样 | 2 | 1 | PID 仍为 B，心跳和内存暂不可用 |
| T5 | A 的 `heartBeat()` 发现代次不符并返回 `false`，宿主撤销 A 的 Timer | 2 | 1 | 不改共享行，A 继续排空业务 |
| T6 | B 再次成功采样 | 2 | 2 | 恢复展示 B 的样本 |

T4 可能覆盖 B 的有效样本。旧数据不会归给 B，也不会改变 B 的 PID、登记时间或关闭通知。若 B 一直阻塞，T6 可能迟迟不发生。此时持续显示采样不可用，不能用 A 的时间解除告警。整个过程中，A 的 `getGeneration()` 始终为 1，B 的始终为 2。

### 5.4 查询与停报

- **身份。** 查询按 Key 一次读取整行。在同一份行数据上核对各组代次。列表逐行读取，不承诺所有 Key 在同一个时刻采样。
- **心跳。** `heartbeatGeneration = 0` 表示尚无样本。代次不匹配时，时间、延迟和内存全部返回 `null`，不影响身份字段。下一次有效写入可恢复采样组。
- **关闭。** 只有 `shutdownGeneration = generation` 才返回 `shutdownAt`。若旧代通知迟到并覆盖本代通知，只能返回 `null`，不能据此认定当前进程仍在运行。关闭通知不清空 PID，也不删除最近一次有效采样。
- **写入结果。** 写入前确认失配就跳过写入，`heartBeat()` 返回 `false`。写入成功只说明提交完成，读取端仍需校验。底层错误抛出异常，不自动修复、补登记或重试。

### 5.5 强杀、登记失败与容量

| 场景 | 结果 |
| --- | --- |
| 新进程登记前退出 | 没有新行，也不递增代次。旧行如存在则保持原样。独立监管仍须回收并通知已注册的退出回调 |
| 进程成功登记后被强杀，无继任者 | 可能没有任何关闭通知。保留最后登记的 PID、代次和已有采样，不主动探测或判定死亡 |
| 同一 Key 被重新拉起 | 直接登记新一代。即使系统复用 PID，也能通过代次识别新运行 |
| 新 Worker 登记失败 | 本地不标为已登记，原记录可能继续显示旧 Worker 的上报。参数错误可由宿主修正后提交。组件不自动重试，宿主不能让已被替换的旧进程重新抢占该行 |
| 表满、字段超长或底层操作失败 | 显式报告错误，不截断、不删除其他行、不运行空转心跳。按 Registry 生命周期内不同 Key 总数和哈希冲突余量规划容量 |
| 原生写入途中强杀 | 不承诺事务回滚或识别部分写入。监管不依赖共享表 |

代次校验处理正常表操作之间的交错。写入中被强杀时，[Swoole 的行锁接管](https://github.com/swoole/swoole-src/blob/v6.2.4/src/memory/table.cc#L221-L270)与[逐字段复制](https://github.com/swoole/swoole-src/blob/v6.2.4/src/memory/table.cc#L471-L500)由底层处理。中断可能留下仅凭代次无法识别的部分数据。组件不加外部锁，不提供事务回滚或数据修复。宿主或 Supervisor 根据本地信息回收，独立运行时由业务决定是否再次拉起。

## 6. 心跳与阻塞观测

### 6.1 首拍与调度

`AbstractProcess::enter()` 仅在已绑定 Registry 时调用 `memory_reset_peak_usage()`，位置在 `registerProcess()` 之前。Server 和 Supervisor 共用该入口，每次重新拉起都执行一次。父进程的历史峰值不会计入子进程，fork 后仍占用的内存会计入。重置影响当前进程内读取 PHP 峰值的所有代码，业务后续自行重置时，下一拍直接反映新的统计周期。

受管自定义进程的首拍紧跟登记，发生在周期 Timer、信号及 Pipe 回调和业务入口之前。首拍采集时间和内存，建立本地单调时间基线。实际 PID 在写入前由 ProcessTable 核对。首拍没有上一拍，最近延迟、最大延迟与最大值发生时间均为空。首拍成功才安排固定 100 ms 的周期心跳。返回 `false` 只影响调度，不阻止业务入口执行。

原生 Worker 和业务自行创建的孙进程由宿主决定是否在入口重置峰值，并负责首拍、周期调度与清理。若要观测业务初始化耗时，在初始化前完成首拍。只登记不采样时，登记时间不充当心跳。所有 Reporter 共用 `ProcessReporter::HEARTBEAT_INTERVAL_MS`，间隔不随登记写表，也不随查询返回。宿主若以其他节奏手动采样，延迟仍以 100 ms 为基准，不能据此直接判断阻塞。

**孙进程独立上报。** 在第一次 fork 前创建 Registry。孙进程继承同一张共享表，使用独立 Key 调用 `registerCurrent()`，不能沿用父进程的 Reporter。祖父进程通过 `getProcessInfo()` 或 `getProcessInfoList()` 查询。`parentPid` 只记录登记时取得的父 PID，父进程退出后不回写。登记不会新增进程定义，也不会把监管权转交给祖父进程。完整调用见 [README 高级示例](README.md#grandchild)。

### 6.2 本地采样与共享写入

1. Reporter 检查本地关闭标记。已停报时直接返回 `false`。
2. 读取当前单调时间和墙上时间。有上一拍时，计算 `max(0, 两次回调的单调时间差（毫秒） − ProcessReporter::HEARTBEAT_INTERVAL_MS)`。用严格大于更新本代最大值及发生时间，首次可计算的延迟作为初始最大值。
3. 在本地推进回调基线，用 `memory_get_usage(true)` 和 `memory_get_peak_usage(true)` 读取当前值和峰值。两项都包含 PHP 内存管理器保留的空闲空间，均不代表进程的常驻内存（RSS）。Reporter 直接上报 PHP 返回的峰值，不重置峰值，也不根据历次心跳自行计算。
4. 交给 ProcessTable 核对代次与实际 PID。失配时返回 `false`，匹配时写入整组采样。底层错误直接抛出，不回滚本地回调时间。若宿主处理异常后再次调用，仍按实际两次回调的时间差计算。共享表中的 `lastHeartbeatAt` 只反映已经写入且通过代次校验的采样。

| 相对时间 | 事件 | 最近延迟 | 本代最大延迟 |
| --- | --- | ---: | ---: |
| 0 ms | 登记后立即首拍 | null | null |
| 100 ms | 首次周期回调准时 | 0 ms | 0 ms |
| 10100 ms | 同步阻塞，两拍相隔 10 秒 | 9900 ms | 9900 ms |
| 10200 ms | 下一次周期回调准时 | 0 ms | 9900 ms |

Reporter 保存只有连续采样才能得到的延迟信息。调用方依据原始时间自行判断是否逾期。心跳停止不能证明进程已经死亡，持续心跳也不能证明业务可用。

## 7. 调用方如何识别连续拉起

同一 Registry、同一 Key 下，调用方可对比两次查询的 `generation`、`pid` 和 `registeredAt`。下例为观察者自行保留的三次查询结果，Registry 始终只存一行。

| 观察时刻 | pid | generation | registeredAt（展示为本地时间） |
| --- | ---: | ---: | --- |
| 10:00:00 | 1001 | 1 | 09:59:50 |
| 10:00:05 | 1023 | 3 | 10:00:04 |
| 10:00:10 | 1045 | 6 | 10:00:09 |

第一次与最后一次查询相隔 10 秒，代次从 1 变为 6，其间发生 5 次成功换代。正常重载也会换代，登记前退出则不可见。独立运行的业务若需要统计每次实际退出，可在父进程的 `onProcessExit()` 中记录。服务或 Registry 重建后，宿主必须放弃旧比较基线。频率判断、历史、告警和再次拉起策略均由业务决定。

<a id="registry-runtime"></a>

## 8. 注册、运行与管理

### 8.1 一份 Config 只绑定一个定义

自定义进程通过 `$registry->addProcess($process)` 注册。统一读取 `$process->getConfig()->getProcessId()` 作为定义索引，不允许另传 ID。`processName`、`processGroup` 均为必填，允许重复，不参与查重或授权。Registry 不需要对象到 Key 的反向索引。

| 阶段 | 调用位置 | 身份与约束 |
| --- | --- | --- |
| 创建配置 | `new ProcessConfig()` 或 `new ProcessConfig(processId: 'orders/0')` | 自动生成或显式指定一次，立即可读。尚未占用注册器中的位置 |
| 注册定义 | fork 前，`$registry->addProcess()` | 检查注册开放、名称和分组必填、Key 唯一和对象归属。尚未取得句柄时还须校验 Pipe 组合，通过后绑定定义 |
| 自定义进程登记 | 子进程入口调用包内 `registerProcess($this)` | 直接从已绑定对象的配置取得 Key、名称和分组，不重复校验 |
| 原生进程登记 | 宿主调用 `registerCurrent()` | 由 Registry 校验稳定 Key、名称和分组，无需构造配置，不得使用自定义进程的 Key |
| 重启或平滑重载 | `ProcessSupervisor` 或 Swoole Server | 沿用原定义与 Key，新进程自行登记并接管该行。上一代退出不释放定义绑定 |

**Key 的生成与校验**

1. 只有构造参数为 `null` 时才自动生成，例如使用 16 个随机字节的 32 位十六进制表示。自定义与原生进程的 ID 都允许纯数字字符串，拒绝空串、全空白、含 NUL 或超过 63 字节的值。名称最多 256 字节，分组最多 128 字节，均不截断。校验时机见第 4.2 和 4.4 节。
2. 注册时拒绝空串和全空白的名称或分组，`"0"` 有效。不自动裁剪、替换或转为 `null`。`addProcess()` 遇到 Key 或对象归属冲突抛出 `LogicException`，保留原定义、共享行和绑定。已绑定其他 Registry 的对象不能再次接管。
3. 自定义进程定义保存在父进程本地，注册时不占共享表行。重启沿用原定义，退出不释放 Key。自动 ID 随配置对象存续，重新构造配置不会自动找回原 ID。需要跨服务启动保持相同逻辑名称时应显式传入。

**防止不同来源误换代。** `registerCurrent()` 先查本地定义集合，即使对应自定义进程还没有启动，也拒绝占用其 Key。反过来，原生进程已登记时，新增同 Key 的定义也应失败。ProcessTable 对已有行再次核对来源，不得把原生登记和自定义登记互相当作继任者。失败时不得递增代次或覆盖原 PID。

例如主框架为原生 Worker 分配 `worker/0`，业务消费者使用 `orders/0`。同一来源的槽位仍由宿主保证唯一。定义收集应在相关子进程 fork 前完成，不允许在多个进程中并发增改本地定义集合。

### 8.2 同一进程类注册多次

每次成功调用 `addProcess()` 增加一个独立的逻辑进程定义。集合按 `processId` 索引，不能用类名、名称或分组去重。各定义的原生句柄、可选 Pipe 和运行状态相互独立。

三个同名消费者的完整注册过程见[第 4 节示例 E](#example-e)。

| 情况 | 约定 |
| --- | --- |
| 分别调用两次 `new ProcessConfig()` | 构造时各自生成 Key，即使业务字段完全相同也可以分别注册 |
| 两个 `new OrderConsumer($config)` 共用同一份配置 | 两次读取到相同 Key，拒绝第二次注册 |
| `clone $config` 后再次注册 | 克隆保留只读 Key，原 Key 已占用时拒绝注册。新增独立进程应新建配置 |
| 两个定义显式指定相同 ID | 注册时报告冲突，保留原定义。运行期间同一逻辑进程的换代沿用原 ID，不重新调用 `addProcess()` |
| 重复传入同一个进程对象 | 拒绝重复添加，保留首次绑定的定义和句柄 |
| 同名进程查询 | `getProcessInfoList()` 按逻辑 ID 保留所有同名进程。重载期间每个 ID 只展示最后成功登记的一代 |

仅 `orders/1` 被强杀并重新登记时，只有该 Key 的 `generation` 递增。其他消费者的身份和心跳基线保持不变。

<a id="registration-boundary"></a>

### 8.3 Server 和 Supervisor 如何关闭定义注册

注册定义与运行时登记是两个独立操作。父进程收集定义后选择一种运行方式。仅观测原生 Worker 时可直接登记，无需启动监管器。

```text
Server       attachToServer() → closeRegistration() → 逐个交给 Server
Supervisor   start() 或 run() → 确认定义集合非空 → closeRegistration() → 确认父进程 PID → 逐个启动
```

Registry 通过唯一的私有标记 `$registrationClosed` 记录是否还能添加和交付定义。初值为 `false`。包内 `closeRegistration()` 首次调用将其设为 `true`，再次调用抛出 `LogicException`。没有重新开放注册的方法。该标记只在同一父进程的同一 Registry 实例内生效，不跨 fork 同步，也不表示进程已经启动成功。

| 操作 | 注册开放时 | 注册关闭后 |
| --- | --- | --- |
| 构造 Supervisor，获取定义或原生句柄 | 不改变标记 | 允许，不授予控制权 |
| `addProcess()` | 校验并绑定 | `LogicException` |
| 挂载 Server 或首次整体启动 Supervisor | 先关闭注册，再逐个取得句柄并挂载或启动 | `LogicException`，禁止重复提交、混用运行方式或由第二个 Supervisor 接管 |
| `registerCurrent()`、`registerProcess()`、查询及上报 | 按各自的登记和身份约束执行 | 约束不变 |
| 单独启动或回收后重启已有定义 | 尚未接管，不能执行 | 仅由已接管的监管父进程操作，不再调用 `closeRegistration()` |

**关闭注册与失败边界。** `closeRegistration()` 不遍历或复查定义。Supervisor 要求至少有一个自定义进程定义。首次启动时集合为空，抛出 `LogicException`，注册仍开放。Server 可挂载空集合。关闭后，即使第一个句柄创建失败、只提交或启动部分进程，也不回滚或重新开放注册。配置对象本身不冻结。

**Server 挂载。** 顺序交付 A、B、C、D 时，A 返回编号 `0` 代表成功。C 返回 `false` 时抛出标明 C 身份的 `RuntimeException`，C 直接抛错则原样传播。两者均停止提交 D。A、B 可能已经生效，Registry 不记录已交付集合，不回滚、不重试。后续处置和业务就绪由宿主决定。参见 Swoole 6.2.4 的 [编号分配](https://github.com/swoole/swoole-src/blob/v6.2.4/src/server/master.cc#L1765-L1774)和 [addProcess 返回值](https://github.com/swoole/swoole-src/blob/v6.2.4/ext-src/swoole_server.cc#L2625-L2636)。

#### 独立启动与部分失败

`ProcessSupervisor::start()` 在成功关闭注册后、首次启动前记录父进程 PID。批量启动直接把已取得的定义交给 `launch()`，无需逐个重复查询定义和核对监管权。单独启动由 `startProcess()` 先核对监管权、定义及运行状态。两条路径都由 `launch()` 取得原生句柄并直接调用 `Swoole\Process::start()`。每取得一个新 PID，立即建立本地双向关联，无需等待登记、首拍或业务就绪。`run()` 使用同一条整体启动路径。

假设按 A、B、C、D 启动，C 的原生启动失败。

| 定义 | 失败时的本地关系 | 调用方捕获异常后的选择 |
| --- | --- | --- |
| A、B | 已有 PID，继续受管 | 继续 `wait()` 回收或用 `shutdown()` 请求关闭 |
| C | 未创建子进程，不触发退出通知 | 条件恢复后调用 `startProcess('C')` |
| D | 整批启动已中断，尚未尝试 | 需要时调用 `startProcess('D')` |

不回滚 A、B，不重新开放注册，也不重复执行整批启动。首次和后续启动若只返回 `false`，抛出注明操作、Key 与类名的 `RuntimeException`。原生调用直接抛错则原样传播。即使首个启动失败，也只有已接管的父进程可以继续按 Key 启动。

**调用方负责每次 fork 的运行环境。** 首次启动、`startProcess()` 和 `wait()` 回收后触发的重启都必须由专用 CLI 父进程在协程外执行，且不能有阻止 fork 的 Swoole 异步线程。即使首次启动成功，父进程后续启用异步线程也可能影响重启。子进程是否启用协程仍由自身配置决定。

Supervisor 不检查 SAPI、协程上下文或异步线程状态。违反原生限制可能直接终止监管父进程，调用方不能依赖捕获 `LogicException` 来恢复。Swoole 6.2.4 的 [swoole_fork()](https://github.com/swoole/swoole-src/blob/v6.2.4/src/core/base.cc#L289-L313) 遇到系统 fork 失败时可能在底层等待并重试。Supervisor 不额外实现启动重试，不承诺底层立即返回。

<a id="supervisor-exit"></a>

### 8.4 父进程等待、回收与退出决策

**串行调用约定。** 业务负责串行执行同一 Supervisor 的启动、回收和控制操作。异步信号或其他并发回调不得打断正在执行的管理方法并直接调用另一个管理方法。组件不为业务异步重入提供保护。例如重启期间收到停机信号，当前启动可以先完成，主循环随后调用 `shutdown()`，将刚建立监管关系的子进程一并纳入关闭。同步执行的 `onProcessExit()` 仍可按下述约定发起关闭。

独立运行的专用父进程只安排一个回收执行方。[原生 Process::wait()](https://github.com/swoole/swoole-src/blob/v6.2.4/ext-src/swoole_process.cc#L358-L374) 使用 [waitpid(-1, …)](https://github.com/swoole/swoole-src/blob/v6.2.4/include/swoole_process_pool.h#L114-L118)，可能取得任意直接子进程的退出结果。不能混入由其他组件独立回收的子进程，宿主也不能在另一处同时执行原生回收。

#### 一次等待的边界

`wait()` 先校验监管权，再检查本地集合。Supervisor 不为退出回调维护额外的状态标记。业务不得在 `onProcessExit()` 内重入同一 Supervisor 的阻塞或非阻塞等待，也不得在回调内调用 `startProcess()` 启动当前 Key。组件不拦截这两种违规调用，后果由业务承担。回调仍可查询 `hasChildren()` 或调用 `shutdown()`。

| 当前条件 | `wait()` / `wait(true)` | `wait(false)` | 对本地关系的影响 |
| --- | --- | --- | --- |
| 本地没有待回收的子进程 | 直接返回 `false` | 直接返回 `false` | 不调用原生等待 |
| 取得未知 PID | 保持阻塞模式，继续原生等待 | 保持非阻塞模式，继续原生等待 | 不修改受管关系，不通知、不拉起 |
| 取得受管子进程退出结果 | 完成一次处理后返回 `true` | 同左 | 移除旧关联，若成功再启动则记录新 PID |
| 原生等待返回 `false` | 返回 `false` | 返回 `false` | 保留关联，可能是等待被中断或暂时没有结果 |

一次 `wait($blocking)` 最多处理一个受管退出。遇到未知 PID，原生等待已经消耗其退出结果，其他回收方无法再次取得。Supervisor 丢弃该结果，在同一次调用内继续调用 `Swoole\Process::wait($blocking)`，直到取得受管退出或原生返回 `false`。退出回调或重新启动抛错时直接传播异常，已完成的回收仍然有效。

`run()` 调用一次 `start()`，随后在 `hasChildren()` 为真时阻塞执行 `wait()`。若最后一个子进程刚被重新拉起，新 PID 仍然受管，循环继续。若剩余集合为空，正常返回。阻塞等待未取得结果而集合仍非空时，`run()` 抛出 `RuntimeException` 交还控制权，既不丢弃关系也不持续空转。

**父进程信号由宿主调度。** `run()` 不安装 SIGTERM、SIGCHLD 处理器，不驱动父进程的 Swoole 事件循环。阻塞等待期间不保证及时调度事件回调。要处理外部停机命令或业务计时，使用 `start()` 和宿主驱动的 `wait(false)`，见[示例 K](#example-k)。这不改变自定义子进程对 SIGTERM 的处理。

#### 一次退出的处理顺序

1. 从原生回收结果读取 PID、退出码和信号，按 PID 找到 Key 和原定义，保存本次管理意图。移除旧 PID 和 Key 的运行关联。不要从可能已被复用的原生句柄读取本次退出 PID。
2. 若设有回调，父进程同步调用一次。自然退出、登记前退出、外部强杀、主动停止和整体关闭均适用。即使没有共享行或子进程没有执行 `onShutDown()`，通知规则也不变。
3. 回调正常返回后重新检查整体关闭标记，再按下表决定是否拉起。回调执行期间若调用 `shutdown()`，已回收的目标也不能重新启动。
4. 需要再次启动时复用原定义、配置、Key、原生句柄和 Pipe，成功后才记录新 PID。新进程自己登记并取得新的 Reporter。回调或再次启动抛错时，旧 PID 仍已移除，不建立新的监管关系。

| 决策条件，按优先级排列 | 结果 |
| --- | --- |
| 回调抛错 | 不再启动，原异常交给调用方。已经回收的旧 PID 保持移除 |
| 整体关闭、主动 `kill()` 或 `stop()` | 忽略回调的拉起请求，不再启动 |
| 有效的显式 `restart()` | 启动一次。回调正常返回的 `true` 或 `false` 均不改变这次显式决定 |
| 无管理意图，包括意外被外部发送 SIGKILL | 只有回调明确返回 `true` 才启动一次。未注册、已清除或返回 `false` 时保留定义，结束本次运行 |

**回调和失败由业务负责。** 退出码、信号、心跳和登记情况都不自动触发重试。同步回调阻塞会延迟其他子进程的回收。组件不新增协程、计时器、重试次数限制或退避策略。回调抛错或再次启动失败时，父进程不包装 `ProcessException`。调用方捕获异常后决定继续监管还是关闭并回收其他子进程。

### 8.5 管理使用本地子进程关系

`hasChildren()` 在接管前返回 `false`。接管后仅监管父进程可调用，依据本地待回收集合判断，已退出但未回收的 PID 仍计入。fork 后子进程使用继承的 Supervisor 或其他 PID 不匹配的调用均抛出 `LogicException`。

等待和控制操作在未接管或 PID 不匹配时均抛出 `LogicException`。监管父进程只向本地尚未回收的正数 PID 发送信号。Registry 提供原定义与句柄，运行信息只用于观测。

| `orders/0` 的阶段 | 监管父进程的本地信息 | Registry 的观测结果 |
| --- | --- | --- |
| 第一次登记成功 | 当前子进程 PID 1001 | 第 1 代，PID 1001 |
| 父进程已回收 1001 | 暂无可控制的子进程 | 仍可能显示第 1 代，PID 1001 |
| 复用句柄启动 1002，尚未登记 | 已可停止及回收 1002 | 仍可能显示第 1 代，PID 1001 |
| 1002 登记成功 | 仍管理 1002 | 第 2 代，PID 1002 |

回收后旧关联立即失效，即使系统复用相同 PID 也应重新建立关联。原生对象残留的 PID 和共享表中的 `processId + generation + pid` 都不授予控制权。跨进程转交、远程控制、指定代次的请求及核验由主框架或宿主负责。

<a id="supervisor-control"></a>

### 8.6 按 Key 管理与整体关闭

#### 单独启动

`startProcess($processId)` 适用于部分启动失败后的补齐、业务暂停后的恢复和由业务安排的延迟启动。成功时返回新 PID。未知定义抛出 `InvalidArgumentException`。以下情况抛出 `LogicException`，且不触发原生启动。

- Supervisor 尚未接管，或当前进程没有监管权。
- 旧进程仍待回收，包括已经发送 `SIGTERM` 或 `SIGKILL` 的情况。
- Supervisor 已进入整体关闭。

#### 控制请求与优先级

`stop()`、`kill()` 和 `restart()` 均只发起请求，不在方法内执行 `wait()`。确认监管权后只查本地受管关系。Key 未知、从未启动或子进程已回收时均返回 `false`。返回 `true` 表示请求已受理，退出和重新启动仍由回收结果确认。

同一子进程尚未回收时，以下表格描述已受理请求与新请求的组合。表内受理或保留相同请求均返回 `true`，无需重复发送已经送达的信号。

| 当前意图 | `restart()` | `stop()` | `kill()` |
| --- | --- | --- | --- |
| 无 | 发 SIGTERM，回收后重启 | 发 SIGTERM，回收后停用 | 发 SIGKILL，回收后停用 |
| 重启 | 保留重启 | 取消重启，不重复发 SIGTERM | 发 SIGKILL，取消重启 |
| 协作停止 | 返回 `false` | 保留协作停止 | 发 SIGKILL，升级为强制停止 |
| 强制停止 | 返回 `false` | 保留强制停止，不降级 | 保留强制停止 |

整体关闭优先于表中任何启动意图。信号发送失败时保留待回收关系，不把失败的通知记为已送达。原生返回失败值时报告 `RuntimeException`，直接抛出的异常原样传播。

#### 整体关闭与强制停止

`shutdown()` 先设置整体关闭标记、取消所有待执行的重启，再向仍需通知的受管子进程发送 SIGTERM。已有 SIGTERM 通知无需重复发送，已强制停止的目标不降级。即使个别通知失败也继续尝试其余目标，最后报告首个错误。重复关闭可再次尝试尚未送达的目标。

关闭阶段禁止新启动，不再受理重启。仍允许 `wait()`、`hasChildren()` 以及针对未回收目标的 `kill()`。`shutdown()` 不等待退出，不设置超时，也不自动发送 SIGKILL。业务决定何时强制停止。`kill()` 不保证子进程执行清理，但父进程仍须回收并通知已注册的退出回调。

例如 `orders/0` 已请求重启并正在排空。此时业务要求停机，`shutdown()` 取消重启且不重复发送 SIGTERM。若业务期限已到，`kill('orders/0')` 发送 SIGKILL。只有 `wait()` 取得退出结果后才移除该 PID。即使回调返回 `true`，也不会启动下一代。

<a id="socket-lifecycle"></a>

## 9. Socket 服务进程

### 9.1 监听、分发与业务扩展

`AbstractSocketProcess` 是包内公共实现。业务通过 `AbstractUnixProcess` 或 `AbstractTcpProcess` 使用下述受保护的扩展方法，完全自行实现 Socket 服务时继承 `AbstractProcess`。两个服务基类的构造函数分别约束配置类型，内部实现可以直接调用 `isAsyncCallback()`。`@internal` 不在运行时限制继承。业务直接继承内部类或传入不匹配的配置时，自行承担后果。

`AbstractUnixProcess` 和 `AbstractTcpProcess` 分别接收专用配置，在各自的 `run()` 中创建并绑定 Socket。绑定成功后，调用 `$this->listen($server, $config->getBacklog())` 建立监听并触发 `onListenReady()`。`parent::run($arg)` 至此返回，子类可继续执行初始化代码。

两者均要求协程环境。业务实现 `onAccept(Socket $client)`，可覆盖 `onListenReady()`。服务基类的 `run()` 可以重写，业务如需内置监听循环，自行决定何时调用 `parent::run($arg)`。遗漏父类调用，组件不会自动补启动。

- 两个具体基类的 `createSocket()` 返回未绑定的 Socket。TCP 的默认实现选择地址族并按配置设置 `SO_REUSEPORT`，Unix 创建 `AF_UNIX` 流式 Socket。需要追加选项时，先调用 `parent::createSocket()`，设置完成后返回该对象。后续绑定和监听仍由 `run()` 完成。
- 子类可重写 `acceptLoop(bool $asyncCallback)` 定制接收循环，也可只重写 `handleConnection(Socket $client)` 包裹一次连接处理。复用默认流程时调用同名父类方法，避免再次对父类抛出的异常调用 `onException()`。自行替换循环时，由子类处理停机、连接分发与异常。
- `AbstractSocketProcess::invokeRun()` 先调用 `parent::invokeRun()`。只有整个 `run()` 正常返回且监听引用仍存在，才读取一次 `asyncCallback` 并进入 `acceptLoop()`。`onListenReady()` 或后续初始化抛错时跳过循环。业务可通过 `getSocketServer()` 访问原生监听 Socket。
- `asyncCallback` 默认为 `true`，每个连接在独立协程执行。设为 `false` 时在监听协程串行处理。已交付的客户端由业务负责关闭。串行与并发共用 `handleConnection()`。`onAccept()` 抛错后，`onException()` 正常返回只结束本次回调。未处理的异常可能导致进程退出。
- `accept()` 返回 `false` 时，若监听已由组件关闭则正常结束。`EINTR`、`EAGAIN`、`ECONNABORTED` 和 `ETIMEDOUT` 继续接收。其他错误（包括 `EMFILE`、`ENFILE`、`ENOBUFS`、`ENOMEM`）立即抛出带原错误码的 `RuntimeException`，由 `acceptLoop()` 交给 `onException()`。业务吞掉异常后，心跳可能继续，接收循环不会自动恢复。
- `Coroutine::create()` 抛出的异常原样向上传播，返回 `false` 时抛出 `RuntimeException`。分发失败时组件不主动关闭客户端或监听 Socket，不重试、不降级。`acceptLoop()` 将创建失败交给 `onException()`，钩子正常返回时也结束接收循环。业务吞掉异常后自行负责监听和进程的后续处理。
- 两类服务的 `backlog` 均默认 2048。调用者负责参数合理性，组件不额外校验地址、端口、路径长度和 backlog 范围。设置选项、绑定或监听失败时报告错误，不更改参数重试。
- `acceptLoop()` 只捕获接收连接和创建协程的异常。串行 `handleConnection()` 在该捕获范围外执行，此时父类的 `invokeRun()` 也已返回。钩子重抛时按[统一异常流程](#process-errors)直接传播。初始化或接收循环失败后，业务若处理异常并继续运行，仍需自行处置监听资源。

### 9.2 TCP 地址族、端口复用与动态端口

`host` 使用 IP 字面地址。创建 Socket 时，含冒号选择 `AF_INET6`（如 `::1`、`::`），其余选择 `AF_INET`（如 `127.0.0.1`、`0.0.0.0`）。仅选择地址族，不增加配置项，不解析域名或设定双栈策略。组件按原值传递配置，实际生效行为由 Swoole 和系统决定。

`host` 和 `port` 通过构造函数指定。`reusePort` 默认开启，绑定前设置 `SO_REUSEPORT`。业务调用 `setReusePort(false)` 时不启用该选项。希望多个不同 Key 的 TCP 进程共用一个固定端口时，各监听者都应启用复用，并确认部署平台支持。

`port = 0` 允许系统分配端口。监听成功后业务通过 `getSocketServer()?->getsockname()` 读取实际地址，取得地址后再发布。原配置不回写动态端口，Registry 不增加地址字段。见[示例 G](#example-g)。

### 9.3 Unix 路径独占与残留文件

业务为每个逻辑进程分配独占路径，保证旧监听释放后再交给下一代，并负责目录安全、文件权限、属主及属组。组件不修改 `umask`，不主动设置权限或所有权。路径检查应识别链接本身，包括目标已不存在的符号链接。

| 启动时的路径 | 处理 |
| --- | --- |
| 不存在 | 直接绑定 |
| 已有 Unix Socket 文件 | 按独占约定视为残留，先移除再绑定。移除失败则报告错误 |
| 普通文件、目录、符号链接或其他非 Socket 类型 | 拒绝删除和覆盖，报告错误 |

不通过连接探测判断旧端点是否存活，不加文件锁或 PID 文件。正常关闭由 [Swoole 原生释放流程](https://github.com/swoole/swoole-src/blob/v6.2.4/src/network/socket.cc#L447-L477)处理路径。业务若让两个存活进程共用同一路径，启动或释放时可能删除另一进程的路径。组件无法保证这种并发使用的结果。

### 9.4 关闭与初始化交错

`AbstractSocketProcess` 的默认 `onShutDown()` 调用 `closeSocketServer()`。子类也可单独调用该方法停止接收新连接，进程、心跳和已交付的连接不受影响。业务处理异常或重写的 `acceptLoop()` 返回时，组件不会据此关闭监听。

`closeSocketServer()` 先把 `$this->socketServer` 保存到局部变量 `$server`，再将 `$this->socketServer` 置为 `null`，最后执行 `$server?->close()`。没有监听时跳过关闭。即使 `close()` 立即唤醒等待中的 `accept()`，协程也能看到空引用并正常结束。清理不调用 `getSocketServer()`，不增加停机标记。

第一次和后续每次调用 `accept()` 前都检查监听引用。若 `onListenReady()` 或串行 `onAccept()` 在协程挂起期间收到停机通知，恢复后看到引用已清空就结束循环。正在等待的 `accept()` 因主动关闭而返回也按正常收尾处理。

业务覆盖关闭钩子时须调用 `parent::onShutDown()`。前置清理可能抛错时由业务用 `finally` 确保调用。进入 PHP 退出阶段时先判断能否进行异步操作。

子类可能在 `run()` 中等待连接池初始化时收到关闭通知，当时还没有监听可关。业务按自身需要记录停机状态，恢复后自行决定是否调用 `parent::run($arg)`。基类不暴露清理标记，也不会为遗漏父类调用或停机后继续创建的资源再次触发关闭钩子。

<a id="acceptance"></a>

## 10. 验证清单

使用真实子进程、独立观察者、临时 Socket 和有超时的回收逻辑。优先验证 PHP 8.2 与较新 PHP、Swoole 6.2+ 的协程及非协程路径。

| 场景 | 观察与断言 |
| --- | --- |
| 脱离 Registry | 单个进程直接启动并回收。NONE、STREAM、DGRAM 分别验证无监听与双向通信 |
| 框架统一接入 | 框架在 fork 前创建 Registry。Task 和 Crontab 只提交定义。宿主统一挂载一次，无需创建 Supervisor。重复接入由业务组件处理。两份独立 Registry 的表和集合互相隔离 |
| 独立监管 | `getRegistry()` 返回注入实例。构造不启动，无第二张表。仅监管从定义集合实际启动的子进程，不接管仅上报的 Worker。Server 与独立路径使用同一查询契约 |
| 定义与运行查询 | 注册后可获取进程对象，首次登记前无运行信息。启动后可读 PID。原生 Worker 只出现在运行查询中，重拉不会增加定义 |
| 注册关闭 | 单独取得句柄、构造 Supervisor 或首次启动因定义集合为空而失败时仍能追加。批量取得句柄前注册已关闭。即使首个或中途失败也不能追加、重复挂载、混用运行方式或由第二个 Supervisor 接管。空集合挂载后同样关闭 |
| 关闭后的可用能力 | 仍可查定义和运行信息、登记自定义子进程和原生 Worker、上报、停止及再次拉起已有定义。重新拉起不会再次关闭注册 |
| 配置与挂载 | 先取句柄和先注册均可。编号 `0` 成功，`false` 抛出可定位进程的 `RuntimeException`，底层抛错原样传播。立即中断，无重试、回滚或已挂载列表 |
| 句柄复用 | 独立父进程回收后复用同一原生句柄。覆盖无 Pipe、STREAM、DGRAM 和连续启动，检查 Pipe 引用、残留消息和 PID 复用时的原生启动结果。组件不代处理消息 |
| 字段与配置 | 验证 ID、名称、分组的 63、256、128 字节上限与多字节输入。配置默认名称和分组为 `''`。Setter 允许暂存超长值。`addProcess()` 与 `registerCurrent()` 拒绝超长、空串和全空白，接受 `"0"`。失败不占 Key，修正后可重新提交 |
| 配置 API | `getProcessId()` 返回构造时确定的 Key。基础配置 Setter 返回原对象，可继续链式调用子类的专有 Setter |
| 共享表容量 | 非正容量抛 `InvalidArgumentException`。不按定义数量预检容量，实际写入失败时报告错误，不覆盖其他行 |
| 进程标题 | Server 进程模式及独立启动均在子进程内调用 `cli_set_process_title()`，无名称时跳过。返回 `false` 时仍进入业务，登记名不变。验证宿主处理警告的行为，见[第 11 节](#implementation-validation) |
| 登记来源冲突 | 自定义进程定义已占用 Key，即使未启动也拒绝同 Key 原生登记。原生记录已存在时拒绝同 Key 自定义进程定义。两种顺序均保留原身份和代次 |
| 登记标记 | 同 PID、同 Key 因名称超长登记失败，修正后可成功。只有共享表登记成功才占用本地资格。首拍出错、关闭或释放 Reporter 后均不能重复登记 |
| 同类多次注册 | 三份同类同名配置产生独立句柄与记录。重启其中一个，只有该 Key 的代次增长。同名和同组不改变归属 |
| Config 唯一绑定 | 构造后、注册前即可读取 ID，修改名称和业务参数不影响 ID。复用或克隆配置、显式 ID 相同、不同组件向同一 Registry 提交相同 Key 均应拒绝。同一对象不可由两个 Registry 接管。冲突后新建不同 ID 的配置可以重试。连续重启不重复占用 Key |
| Pipe 组合 | `PipeType` 的 NONE、STREAM、DGRAM 分别映射为 0、1、2，裸整数触发 `TypeError`。可先开启重定向或监听再选类型。注册或首次取句柄时拒绝无效组合，异常指出具体 Key、类名和原因。失败不改写配置、不绑定对象、不占用 Key，可修正后重试。成功后沿用原配置和句柄 |
| Pipe 事件 | 验证默认关闭、DGRAM 和 STREAM 的自行读写及事件分发。关闭重定向后可直接在保留的 STREAM 上开启监听。回调自行读取，业务提前撤销后基类关闭时不重复撤销 |
| 强制心跳 | 协程及非协程模式各运行一个无 Pipe 的空入口。首拍先于 Timer 和业务，按固定 100 ms 调度，空闲时 PID 和代次不变。TCP、Unix 使用相同周期 |
| 首拍失配 | 模拟首拍返回 `false`，确认不创建心跳 Timer，仍安装其他回调并进入 `run()`，不因失配触发停机 |
| 自然退出 | 脱离 Registry 且无持续事件时可自然退出。清理容许 Timer 或 Event 已释放，不依赖协程环境，不因退出兜底重复通知 |
| 调度与早期终止 | 同步阻塞时允许心跳、Pipe 与信号回调延迟。入口早期在信号处理器生效前终止不要求关闭通知，父进程仍负责回收 |
| Worker 接入 | 宿主负责首拍、按公共常量调度和退出清理。登记不创建 Timer，重复退出通知不重复关闭。登记、心跳和停报抛出的原始异常交给宿主，不包装 `ProcessException` |
| 内存峰值 | 父进程释放大块临时内存后启动受管进程，首拍排除父进程历史峰值。重新拉起时重新统计。原生登记、后续心跳和未绑定的进程入口均不重置峰值 |
| 内存采样 | 核对 `memoryUsage` 和 `memoryPeakUsage` 分别采用 `memory_get_usage(true)` 和 `memory_get_peak_usage(true)` 返回的字节数。未采样时两项均为 `null` |
| 采样基线与空值 | 首拍延迟在表内为 `-1`，查询为 `null`。准时的下一拍延迟为 `0`，最大值也为 `0` 并记录发生时间。两拍相隔 10 秒时延迟为 9900 ms，恢复后最大值保留 |
| 底层故障 | 登记、心跳、关闭或查询失败时异常可见，无自动补登记和重试。模拟宿主自行捕获写入异常后再次采样，验证采用上次实际回调的本地基线 |
| 入口准备失败 | 登记前失败不新增行，登记后失败保留代次。钩子返回或重抛都不执行 `run()`，都进入清理并通知一次。钩子返回时不人为强制退出码 |
| 业务异常 | 验证 `onListenReady()` 和后续初始化抛错时不进入接收循环。串行与并发 `onAccept()` 抛错且钩子处理后，下一条连接仍能得到响应。每个入口对本次捕获通知一次。业务在另一个入口重抛同一对象时仍通知，钩子重抛普通异常只包装一次，`previous` 为钩子抛出的对象 |
| 主动抛出进程异常 | 业务直接抛出 `ProcessException` 也由当前入口交付钩子一次。钩子重抛同一对象或改抛另一个 `ProcessException` 时，外层拿到钩子抛出的原对象，不递归、不重复包装 |
| 主动退出 | 区分入口返回、PHP `exit()` 及原生直接终止。捕获到异常则走一次分发，直接终止不要求关闭钩子执行 |
| 异常定位与清理 | 仅自定义子进程的钩子外层创建进程异常。核对类名、ID、名称、分组、当前 PID、异常链和消息。只设名称、只设分组或两项都为空时仍保留所有标签。匿名进程和匿名异常的类型显示不引入 NUL，保留原始类名和异常对象。验证整数 `41` 和字符串 `"HY000"`、`"00042"` 的值与类型均保持不变。清理抛错仍给关闭钩子执行机会 |
| 查询契约 | 检查 `registeredAt`、`lastHeartbeatAt`、`shutdownAt`、`maxHeartbeatDelayAt` 和各毫秒时长。名称和分组为字符串。单条缺失为 `null`，空列表为 `[]`。数字字符串 Key 仍保留行内字符串 ID，内部 `-1` 和代次标记不外泄 |
| 协作停止 | `run()` 仍在等待时触发停机通知。重复信号、异常和 PHP 退出兜底最多执行一次钩子。验证业务清理自身 Timer、连接和协程，组件不全局清理 |
| Socket 服务 | 默认开启协程。`setAsyncCallback(false)` 保持协程开启，继承的协程开关按传入值保存。监听地址无 Setter，backlog 默认 2048。配置阶段不额外限制业务参数，原生操作失败不降级。接收遇到临时错误继续，资源耗尽直接报告异常。监听期间取得原生 Socket，建立前和建立失败后返回 `null`。未建监听时父类仍可清理。验证重写入口及调用父类关闭方法 |
| 主动关闭监听 | 业务处理监听初始化异常后，监听仍由子类持有。调用 `closeSocketServer()` 后引用为空，受管进程继续心跳，后续正常停机可再次调用该方法 |
| 监听期间关闭 | 模拟 `close()` 立即唤醒等待中的 `accept()`，确认属性已置空，正常结束且不报错。分别暂停 `onListenReady()` 和串行 `onAccept()`，执行父类关闭后恢复。此时 `getSocketServer()` 返回 `null`，监听循环不再调用 `accept()` |
| TCP | 验证 IPv4、IPv6 字面地址选择，端口复用及关闭 `reusePort`。端口为 0 时实际端口可从原生 Socket 读取，配置仍为 0 |
| Unix | 在独占目录中验证强杀后重新绑定残留路径，拒绝普通文件、目录、符号链接和悬空链接。正常关闭释放原生监听，不修改业务的 `umask` 和权限设置 |
| 首次登记与换代 | 首次代次为 1。后续登记即使旧 PID 尚在或 PID 复用也递增。不同 Key 无启动顺序，同 Key 的启动登记依次发生 |
| 新旧心跳 | 按第 5.3 节暂停旧 Worker，在新代首拍后放行。两个 Reporter 的 `getGeneration()` 各自不变。旧数据不可归给新代。下一拍恢复有效采样。发现失配只撤销旧 Timer，不干预业务 |
| 迟到关闭通知 | 旧代关闭写入跨越新登记。读端不显示旧代关闭时间，即使本代通知被覆盖也只返回空值。新 PID 保持不变 |
| 身份与停报 | fork 后继承的 Reporter 即使代次匹配也不能替父进程上报或停报。已登记行丢失时，上报与停报均报告错误。自定义和原生进程互换来源时拒绝登记，原行不变。重复 `shutdown()` 安全，停报后 `heartBeat()` 返回 `false`。不依赖析构触发关闭 |
| SIGKILL | 登记后强杀且没有继任者时保留最后 PID 和有效样本。重新拉起时覆盖同一行。验证监管只使用父进程本地的子进程关系 |
| 连续换代 | 同一 Key 连续换代一万次仍只占一行，调用方可用两次代次差观察成功登记。更换 Registry 后不沿用旧基线 |
| 挂载与部分启动 | 挂载不等 Server 启动，整体启动不等子进程登记或就绪。A、B 成功后 C 失败，D 尚未启动。A、B 仍可回收，C、D 可通过 `startProcess()` 分别启动。首个启动失败也不重新开放注册 |
| 监管权与运行环境 | 子进程通过继承对象发起控制或等待应抛 `LogicException`。测试在满足 fork 条件的父进程中覆盖首次启动、手动启动和回收后重启，子进程协程配置保持不变 |
| 监管查询 | 接管前 `hasChildren()` 为 `false`，等待和控制抛错。接管后父进程对未回收 PID 返回 `true`，子进程查询抛出 `LogicException` |
| 单次回收 | 集合为空不调用原生等待。每次最多处理一个受管退出。暂时无结果时 `wait(false)` 返回 `false`，`hasChildren()` 仍可为真 |
| 未知 PID | 两种模式均先连续返回未知 PID，再返回受管 PID。确认原生等待参数不变，只有受管退出触发回调。未知 PID 后原生返回 `false` 时保留受管关系。验证示例 K 不漏掉后续受管退出 |
| 回调内关闭 | 最后一个子进程的退出回调中 `hasChildren()` 为假。回调发起整体关闭后，即使此前请求了重启且回调返回 `true`，也不得拉起 |
| 组合运行与中断 | `run()` 只整体启动一次，最后一个进程重启后继续等待，全部回收后正常返回。阻塞等待中断且仍有子进程时报告 `RuntimeException`，保留关联。验证由宿主调度父进程信号时的非阻塞回收 |
| 退出回调 | 登记前退出、自然退出、主动停止和外部强杀均在回收后通知一次。仅最后一次设置生效。无控制意图时只有 `true` 触发启动 |
| 监管异常 | 回调抛错原样传播，旧关联已移除，本次显式重启取消，业务仍可稍后手动启动。再次启动失败没有新退出事件，父进程不重试、不包装 `ProcessException`。调用方仍能处理其他子进程 |
| 单独启动与无目标 | `startProcess()` 遇到未知 Key 抛 `InvalidArgumentException`。没有受管子进程时（包括未知 Key），停止、强杀和重启均返回 `false`。仍待回收时拒绝单独启动。已回收后可按需启动，返回新 PID |
| 管理优先级 | 按第 8.6 节逐项验证组合和幂等。显式重启与回调同时请求时只启动一次。停止取消重启，强杀可升级协作停止。主动强杀不拉起，外部强杀听从回调 |
| 整体关闭 | 先取消重启，通知失败不影响其他目标，最后报告首个错误。重复关闭只重试未发送成功的通知。业务仍可主动强杀并继续回收，组件不自动升级 |
| 控制边界 | 共享表缺失、残留旧 PID 或系统复用 PID 时只管理本地受管子进程。接收到未知 PID 不通知也不拉起。Server 托管和原生 Worker 不进入独立退出回调 |

<a id="implementation-validation"></a>

## 11. 实现验证与交付

以下工作在实现阶段进行，验收依据为[第 10 节](#acceptance)与 [RFC](rfc.md) 的冻结约定。

| 事项 | 验证范围 |
| --- | --- |
| 进程标题 | 在 macOS 与 Linux 上使用满足 PHP `^8.2` 的环境和各自兼容的 PHPUnit 11、12、13 版本。以 CLI 和 PHPUnit 启动真实子进程，覆盖 Server 进程模式、独立模式及协程开关。记录设置结果、`E_WARNING`、宿主错误处理和是否进入 `run()` |
| 回收与重启 | 用真实子进程验证父进程信号调度、等待中断、批量退出、同一句柄再次启动及强制停止。用可控的退出结果序列验证未知 PID 的跳过规则 |
| 容量与性能 | 以默认容量 2048 和不同进程规模测量表内存、固定 100 ms 心跳开销、并发采样及全表查询耗时。业务自行规划容量和告警阈值 |
| Socket 服务 | 验证 TCP、Unix 监听和关闭时的协程唤醒顺序，依据验证结果安排发布批次 |
