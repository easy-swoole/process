# EasySwoole Process 组件提案

**讨论稿** · 本文约定组件的职责、对外行为和验收条件。拟定的[代码定义](design.md#code-definition)集中在设计草案第 4 节，包含[虚拟目录与依赖](design.md#dependencies)、[各类方法](design.md#process-config)和[调用示例](design.md#examples)。当前只有设计，尚未发布这些接口。

## 1. 组件目标

`easyswoole/process` 是基于 Swoole 的独立进程组件。业务组件把进程定义交给 `ProcessRegistry`。应用可以把这些定义挂载到 Swoole Server，或把 Registry 交给 `ProcessSupervisor` 独立运行。两条路径共用登记、心跳和查询接口。单个自定义进程也可以脱离 Registry 直接启动。

设计围绕三项可验证的行为展开。

- **空闲常驻。** 加入 Registry 的自定义进程启动后，默认由基类调度心跳。业务入口可以直接返回，无需创建管道或额外任务来保持存活。
- **换代可识别。** 同一逻辑进程重新登记时沿用 Key、更新代次。即使新旧 Worker 同时存在，也能识别迟到的心跳，观察阻塞和短期内反复拉起。
- **回收责任明确。** Server 托管由 Swoole 负责。独立运行时由 Supervisor 回收自己启动的子进程，业务通过退出回调决定是否再启动。

| 项目 | 约定 |
| --- | --- |
| Composer 包名 | `easyswoole/process` |
| 命名空间 | `EasySwoole\Process` |
| 运行环境 | PHP `^8.2`，`ext-swoole >=6.2.0` |
| 依赖边界 | 仅依赖 PHP 与 Swoole，可独立于主框架运行 |

## 2. 注册、观测与监管

`ProcessRegistry` 收集进程定义，提供 Server 挂载、运行时登记和查询。`AbstractProcess` 负责自定义进程入口和清理，`ProcessReporter` 绑定一次成功登记，上报心跳与关闭通知。只有包内的 `Internal\ProcessTable` 直接操作共享表。

**独立监管由公开的 [ProcessSupervisor](design.md#process-supervisor) 负责。** 调用方通过构造函数把 Registry 传给它。Supervisor 读取自定义进程定义，在父进程中管理实际启动的子进程。Registry 不创建或持有 Supervisor，不提供独立启动、等待、停止或重启方法。

### 2.1 主框架与组件如何协作

1. 主框架在 fork 前创建一份 `ProcessRegistry`，通过框架自己的单例入口提供给应用。`easyswoole/process` 本身不实现单例。独立应用可直接构造 Registry，也可以创建多份互相隔离的 Registry。
2. 主框架调用 `Task::getInstance()->attach($registry)`。Task 按自己的配置创建进程，逐个调用 `$registry->addProcess(...)`。Crontab、RPC、FastCache、Bridge 等按相同方式接入。业务自定义进程可以直接加入同一 Registry。
3. 收集完定义，主框架选择一种运行方式。Server 模式调用一次 `$registry->attachToServer($server)`，随后启动 Server。独立模式构造 `new ProcessSupervisor($registry)`，由监管父进程启动并回收子进程。Task 等组件无需感知运行方式。
4. 自定义进程启动后由基类通过已绑定的 Registry 登记。原生 Worker 由宿主在 `WorkerStart` 调用 `registerCurrent()`，无需加入定义集合。双方各自调度心跳。

`attach($registry)`、`attachToServer($server)` 和构造 Supervisor 都不产生运行记录。对照 [Server 挂载](design.md#example-b)、[原生 Worker](design.md#example-c) 和[独立运行](design.md#example-i)三个示例。

### 2.2 运行方式与回收责任

| 场景 | 入口 | 生命周期归属 |
| --- | --- | --- |
| Server 托管 | `$registry->attachToServer($server)` | Swoole Server 负责启动、回收和重新拉起。Registry 不调用原生 `Swoole\Process::wait()`，不自行补拉 |
| 独立运行 | `new ProcessSupervisor($registry)` | Supervisor 在专用父进程中启动、停止并回收子进程。退出后默认不再拉起，业务可注册 `onProcessExit()` |
| 仅观测原生进程 | `$registry->registerCurrent(...)` | 宿主继续管理，登记本身不授予控制权 |
| 自行启动单个进程 | `$process->getSwooleProcess()` | 可完全脱离 Registry，由调用方启动、停止和回收 |

**两种运行方式共用同一个定义注册开关。** `addProcess()` 在父进程中收集定义。Server 挂载和 Supervisor 首次整体启动均在预检通过后、提交第一个句柄或启动第一个进程前调用包内的 `closeRegistration()`。构造 Supervisor、获取句柄和预检失败都不会关闭注册。

- 关闭后再添加定义、重复挂载、再次整体启动、切换运行方式或由另一个 Supervisor 接管同一 Registry，均抛出 `LogicException`。即使只成功挂载或启动了一部分，也不重新开放注册。
- 关闭只限制定义集合。查询、`registerCurrent()`、`registerProcess()`、心跳和停报照常执行。重新拉起已有进程时沿用原定义，不再次关闭注册。
- Registry 仅用父进程本地的 `$registrationClosed` 记录定义注册是否关闭。它不保存 Server、运行模式或启动结果，也不冻结配置。详见[注册边界](design.md#registration-boundary)。

**挂载成功只表示 Server 接收了定义。** `Server::addProcess()` 返回编号 `0` 也算成功。返回 `false` 时抛出带失败进程身份的 `RuntimeException`，底层直接抛错时保留原异常。两者均立即中断挂载，不记录已挂载列表、不重试、不回滚。独立启动取得 PID 也不等待子进程登记或业务就绪。若必须等全部进程可用才接单，由业务维护就绪标记。

### 2.3 独立运行时由业务决定是否再次拉起

专用父进程由 Supervisor 统一回收子进程。每回收一个自己启动的子进程，Supervisor 就将进程定义和本次回收结果交给已注册的退出回调。子进程正常退出、被强杀或在登记前退出，都适用这一规则。原生 `start()` 失败且未创建子进程时没有退出事件。

```text
ProcessSupervisor::onProcessExit(?callable $callback): self
回调签名    (AbstractProcess $process, int $pid, int $code, int $signal): bool
```

- 同时只保留一个回调，重复设置覆盖原回调，传 `null` 清除。父进程同步执行回调。回调阻塞会推迟其他子进程的回收，由业务负责。
- 回调返回 `true` 请求再启动一次，返回 `false` 或未设置回调则不再拉起。Supervisor 不按退出码猜测业务意图，也不内置重试次数、退避或熔断策略。
- 回调抛错时，本次回收仍然生效，不重新拉起，原异常直接交给调用方。再次启动失败也向调用方报告，不产生新的退出事件。调用方自行处理异常并决定如何继续管理其余子进程。
- 主动停止或整体关闭时仍通知已注册的回调，但忽略再次拉起的请求。显式重启只执行一次，不因回调返回 `true` 重复启动。
- 再次启动沿用同一份定义、配置、Key、原生句柄和已有 Pipe。新子进程重新登记并取得自己的 Reporter。残留数据、其他句柄及业务资源由调用方处理。

父进程的 `onProcessExit()` 在回收后执行。子进程的 `onShutDown()` 在清理时执行，强杀时可能没有机会执行。见[独立运行示例](design.md#example-i)和[回收流程](design.md#supervisor-exit)。

## 3. 自定义进程的约定

### 3.1 业务入口与默认常驻

`AbstractProcess` 只接收一个 `ProcessConfig`。`processId` 和 Socket 子类的监听地址（`socketFile` 或 `host`、`port`）在构造时确定，只提供 Getter。所有配置 Setter 返回 `static`，支持链式调用。名称和分组须在注册前设置。所有配置须在首次创建原生句柄、挂载或启动之前完成，以最先发生者为准。组件不复制或冻结配置，越界修改由调用方负责。

**获取句柄与绑定 Registry 不分先后。** `getSwooleProcess()` 首次调用时创建原生句柄，以后返回同一对象。`addProcess()` 校验并绑定定义，不重建句柄。提前取得句柄时，也应在挂载或启动前完成绑定。调用方不得绕过运行方自行启动已绑定的进程，或将已启动的原生句柄交给 Registry 接管。

[四个业务扩展点](design.md#abstract-process)中，普通业务子类只需实现 `run($arg)`。其余为 `onPipeReadable()`、`onShutDown()` 和 `onException()`。

**调用 `run($arg)` 时，基类将控制权交给业务。** 入口返回只结束本次回调，定时器、协程和 Pipe 回调仍可继续运行。组件不据此触发关闭，也不要求业务调用专用等待方法。业务使用 PHP `exit()` 或原生进程退出方法时遵循 Swoole 的实际行为。若抛出异常，按第 3.3 节处理。直接终止进程时不保证执行清理。

业务可以使用同步循环。长时间占用执行线程会延迟心跳、Pipe 和信号回调，开启协程也需要业务让出执行权。组件不另设线程维持心跳，也不保证阻塞期间及时响应停机。

**Pipe、标准流重定向和可读监听默认都关闭。** 使用重定向须先显式选择 STREAM，启用可读监听须先选择 STREAM 或 DGRAM。重定向与可读监听互斥。每个 Setter 只修改自己的属性，冲突时抛出 `InvalidArgumentException` 并保留原配置。详见 [Pipe 组合规则](design.md#pipe-setters)。

开启监听后，基类只将可读事件转交 `onPipeReadable(Swoole\Process $process): void`。业务负责读取、处理 EOF 和错误，按需自行撤销监听。基类不探测对端状态。详见[监听约定](design.md#pipe-review)。

**受管自定义进程默认空闲常驻。** 子进程进入原生回调后先登记，取得 Reporter 就立即调用一次 `heartBeat()`。首拍成功后创建周期 Timer，再安装信号、退出和可选 Pipe 回调，最后调用 `run($arg)`。信号处理器生效前进程被终止，按意外退出处理，不保证任何进程内清理回调。

**心跳只用于观测。** 首拍返回 `false` 时跳过 Timer，继续安装回调并调用 `run()`。周期心跳返回 `false` 时只撤销对应 Timer。两者都不触发停机，不干预接单、监听或排空。底层异常按第 3.3 节处理。

`heartbeatIntervalMs` 默认 1000。显式传入 `null` 表示只登记，不自动采样，也不创建心跳 Timer。脱离 Registry 的自定义进程不自动登记或上报。没有持续事件时，进程可以自然退出，Server 是否重新拉起由宿主决定。

### 3.2 Socket 服务与停机通知

Unix/TCP 服务要求开启协程。`asyncCallback` 默认 `true`，每个连接使用独立协程执行 `onAccept()`。设为 `false` 时在监听协程内串行执行。两类服务都允许重写 `run()`，需要内置监听时由业务调用 `parent::run($arg)`。

- 两类服务的 `backlog` 默认 2048。TCP 使用 IP 字面地址，`host` 含冒号时选择 `AF_INET6`，否则选择 `AF_INET`。组件不解析域名，不额外检查地址、端口、路径或 backlog 的合理性。配置按原值传递，底层自行解释参数。原生操作明确失败时报告错误。
- `getSocketServer(): Socket` 只在监听有效期间返回原生 Socket，未创建或已释放时调用会抛出异常。TCP 的 `reusePort` 默认开启，可显式关闭。端口 `0` 表示动态分配。监听成功后，子类自行调用 `getsockname()` 获取实际地址，配置保留原值。
- Unix Socket 路径由业务保证独占。启动时只清理该路径上残留的 Socket 文件，拒绝删除普通文件、目录和符号链接。正常关闭交给原生 Socket 释放。组件不探测对端、不更改权限、属主、属组或 `umask`。详见[服务约定](design.md#socket-lifecycle)。

**`onShutDown()` 与 `run()` 相互独立。** 首次进入 `cleanup()` 就安排停机通知，即使 `run()` 尚未调用或仍在执行。信号、初始化异常、自然退出和 PHP 退出兜底共用此入口，每次运行最多通知一次。即使停报抛错，组件也通过 `try/finally` 给关闭钩子和必要清理保留执行机会。

- 回调执行时不保证有活跃事件循环或协程上下文。业务自行判断资源是否初始化、当前能否等待，并负责停止接单、撤销自建事件和排空任务。组件只清理自身资源，允许 Timer 和监听已被释放。
- Unix/TCP 基类在 `onShutDown()` 中关闭监听并将内部引用置空。`onListenReady()` 或串行 `onAccept()` 恢复后，基类在下一次 `accept()` 前检查监听是否仍存在。覆盖关闭钩子时须调用 `parent::onShutDown()`。业务初始化可能暂停时，业务自行处理停机后是否继续调用 `parent::run()`。
- `shutdownAt` 表示本代上报了关闭通知。进程仍可能在排空。强杀或崩溃时可能完全没有通知。

### 3.3 原始异常与进程身份

**首次分发不按异常类型过滤。** 自定义子进程在业务回调中捕获的原始 `Throwable`，包括业务主动抛出的 `ProcessException`，都先交给 `onException(Throwable $throwable): void`。钩子默认重抛，正常返回表示已处理。业务可在 `onAccept()` 内自行隔离单连接错误。未处理的协程异常可能影响整个进程。

**在钩子外层决定是否包装。** 钩子抛出 `ProcessException` 时直接传播同一对象。抛出其他类型时才构造 [ProcessException](design.md#process-exception)，保留 `previous` 和原始整数错误码，非整数错误码使用 `0`。同一次传播穿过外层回调时不再通知、不重复包装。

**入口准备失败一律中断初始化。** 登记、首拍、Timer 或事件安装抛错时，通知异常钩子并保证进入清理，给 `onShutDown()` 一次执行机会，不调用 `run()`。业务处理后正常返回时，组件不强制非零退出码，也不再制造异常。首拍返回 `false` 仍只跳过 Timer。

`ProcessException` 仅用于自定义子进程内部。Registry、Supervisor、Reporter 和内部表均不构造它。参数错误用 `InvalidArgumentException`，重复注册、来源冲突和调用时机错误用 `LogicException`，底层仅返回失败值时用 `RuntimeException` 报告运行错误。底层直接抛出的异常保留原类型。原生 Worker、业务自行创建的 Timer 和协程由宿主或创建方处理异常。

## 4. 注册与换代

### 4.1 同类可多次注册，同一 Key 只能绑定一个定义

同一进程类可用不同配置注册多次。`ProcessConfig` 构造时确定 Key，通过 `getProcessId()` 读取。名称与分组均为 `string`，配置默认值为 `''`，登记信息保留字符串。两者可重复，不参与查重或授权。

| 字段 | 字节上限 | 自定义进程 | 原生 Worker |
| --- | ---: | --- | --- |
| `processId` | 63 | 构造时校验，省略则自动生成 | 登记时传入稳定 Key |
| `processName` | 256 | Setter 检查长度，`addProcess()` 检查必填 | `registerCurrent()` 检查必填和长度 |
| `processGroup` | 128 | Setter 检查长度，`addProcess()` 检查必填 | `registerCurrent()` 检查必填和长度 |

注册时名称、分组不得为空串或全空白，`"0"` 有效。参数错误抛出 `InvalidArgumentException`，不截断、不占用注册资格。自定义进程有名称时直接调用 `cli_set_process_title()`，不按操作系统分支。返回 `false` 时组件不主动中断启动。

- **注册定义。** 父进程调用 `addProcess($process)`。同一 Registry 按 Key 查重，复用配置、克隆配置或显式指定相同 Key 都拒绝第二次注册。成功注册后直接绑定进程对象，无需反向索引。
- **自定义进程登记。** 子进程入口通过包内 `registerProcess($process)` 登记，Registry 核对已绑定对象并读取配置。
- **原生进程登记。** 宿主用 `registerCurrent()` 提交稳定 Key、名称、分组和可选的心跳间隔。原生登记不能占用自定义定义的 Key，新增定义也不能占用已登记的原生 Key。冲突时不覆盖原记录。

### 4.2 一张表、一个 Key、一条当前记录

每个 Registry 在 fork 前创建一张 `Swoole\Table`。`processCapacity` 默认 2048，传入非正数抛出 `InvalidArgumentException`。容量由调用方按整个生命周期的不同 Key 数量规划，组件不做容量预算预检，实际写入失败时报告错误。

同一 Registry 生命周期内，`processId + generation` 标识一次成功登记。不同 Key 无启动顺序要求。同一 Key 的启动登记由运行方串行安排。

1. 首次成功登记取得第 1 代。后续合法登记直接递增代次，写入本代 PID 和 `registeredAt`，重置心跳及关闭通知，无需检查旧 PID 是否存活。
2. 仅当共享表登记成功后，Registry 才为当前进程和 Key 设置本地已登记标记，并返回绑定本代的 Reporter。失败不占用资格，调用方可修正参数后再提交。成功后即使 Reporter 已关闭、释放或失效，原进程也不能再次登记。
3. 心跳发现身份失配时返回 `false`。调度方跳过创建或撤销对应 Timer，业务流程照常执行。
4. 记录保留至 Registry 生命周期结束。新一代覆盖同一行。登记前退出不产生记录，也不增加代次。

### 4.3 异步 reload 时，如何识别迟到的旧心跳

`reload_async` 期间两个 Worker 可能同时发心跳。组件只使用 Swoole 原生表操作，不额外加锁。写前检查与实际写入之间可能发生换代，因此读取时还要检查样本归属。

| 场景 | Registry 的行为 |
| --- | --- |
| 旧 Worker 发现表中代次已变 | 跳过写入，停止自己的心跳 |
| 旧 Worker 校验后暂停，新 Worker 登记后旧采样才写入 | 只写采样组，携带旧代次。新 PID、登记代次和登记时间保持不变 |
| `heartbeatGeneration` 为 0 | 本代尚无采样，心跳和内存字段为空 |
| `heartbeatGeneration` 非零且不匹配 | 忽略整组采样，不将旧时间、延迟和内存归给新代 |
| 新 Worker 再次成功采样 | 用本地维护的本代指标恢复整组采样 |

关闭通知也按所属代次校验。若旧写入覆盖了新代数据，读取方只能将该组标记为不可用。没有后续有效上报时，不能还原被覆盖的数据。具体交错顺序见[设计第 5 节](design.md#single-table)。

## 5. 心跳与运行信息

### 5.1 Reporter 的职责

`registeredAt` 记录成功登记时刻，`lastHeartbeatAt` 记录最后一次有效心跳，`maxHeartbeatDelayAt` 记录最大延迟首次发生的时刻，`shutdownAt` 记录关闭通知。`At` 表示 Unix 毫秒时间戳，`Ms` 表示毫秒时长。

| 方法 | 约定 |
| --- | --- |
| `getGeneration()` | 返回自身登记时取得的固定代次。换代后仍返回原值，最新代次由 Registry 查询 |
| `heartBeat()` | 自行获取当前 PID、时间与内存，按本地采样基线计算延迟。提交成功返回 `true`，已关闭或身份失配返回 `false`，底层错误抛出异常 |
| `shutdown()` | 幂等地停止本地上报，身份匹配时提交关闭通知。不操作 Timer，不删除记录 |

Reporter 只在登记进程内使用。调用方不得克隆、序列化或跨进程传递。组件不为违规复制提供额外保护，使用时仍核对实际 PID。

原生 Worker 的登记、首次心跳、Timer 和关闭均由宿主安排。建议在业务初始化前立即采样，再周期上报，退出时先清理自己的 Timer，再调用 `shutdown()`。见[示例 C](design.md#example-c)。

### 5.2 保留原始采样，判断留给调用方

首次心跳建立本地时间基线。后续按实际回调间隔计算最近延迟、最大延迟和发生时间。计算使用单调时钟，公开时间戳为 Unix 毫秒，时长为毫秒，内存为字节。Reporter 不从共享表反推上次回调时刻。

有效采样中的 `0` 是实测值。共享表内部用 `-1` 表示可空数值缺失，查询时统一还原为 `null`。心跳和关闭通知的内部代次标记仍用 `0` 表示尚无上报。详见[空值约定](design.md#table-values)。

例如首拍后业务同步阻塞 10 秒，配置间隔 1 秒，首次周期回调可记录约 9000 ms 的调度延迟。即使之后恢复正常，本代最大延迟仍保留该次观测。

调用方根据最后心跳时间与间隔自行判断逾期，根据相同 Registry、相同 Key 的两次 `generation` 差值观察换代。服务重新启动后由宿主重建比较基线。组件不保存启动历史。频率分析、告警、存活判断和退出分类均由调用方负责。

## 6. 查询、退出与管理

Registry 提供两组查询。定义查询返回父进程注册的自定义进程对象，运行信息查询包含已成功登记的自定义进程和原生进程。

| 查询内容 | 单个进程 | 全部进程 |
| --- | --- | --- |
| 自定义进程对象 | `getProcess($processId)` | `getProcessList()` |
| 进程运行信息 | `getProcessInfo($processId)` | `getProcessInfoList()` |

两个列表都以 `processId` 为索引，遵循 PHP 原生数组键规则。`"0"` 等字符串可能成为整数键，运行信息中的 `processId` 始终是字符串。Bridge 等调用方自行决定序列化格式。

注册后即可取得自定义进程对象。首次成功登记前无运行信息。单条无记录时返回 `null`，列表无记录时返回 `[]`。读取失败抛出异常。运行信息逐行校验代次，未取得的可选值返回 `null`。例如首拍延迟为 `null`，下一拍完全准时的延迟为 `0`。存储时的空值编码由组件内部处理。字段见[设计第 4.4 节](design.md#process-registry)。

**查询只反映最后一次成功登记和有效上报。** 强杀且没有继任者时，原 PID 和最后心跳可能长期保留。新 Worker 登记失败时也可能仍显示旧代。Registry 不探测 PID、不确认死亡、不记录退出原因。宿主或独立父进程自行回收并处理退出结果。

独立运行时，`ProcessSupervisor` 按 Key 查找自己已启动且尚未回收的子进程，依据父进程本地句柄和 PID 执行管理操作。共享表只用于观测。即使新进程尚未登记，父进程仍可停止和回收它。跨进程请求、指定代次的控制和目标核验由宿主负责。见[设计第 8 节](design.md#registry-runtime)。

## 7. 验收重点

| 场景 | 应验证的结果 |
| --- | --- |
| 定义与运行方 | 同类多实例独立管理。名称和分组必填。取得句柄与注册先后均可。两个运行入口共用一次关闭注册的机会 |
| 注册关闭 | 预检失败仍可追加，部分挂载或启动失败后不可追加或切换运行方。已有定义仍可重新拉起，原生 Worker 可继续登记 |
| 挂载失败 | 编号 `0` 成功。`false` 或抛错立即中断，父进程不包装 `ProcessException`。无重试、回滚或已挂载列表 |
| 默认常驻与停报 | 无 Pipe、空入口时默认常驻。首拍失配仍调用入口，周期失配只撤销心跳。无持续事件时可自然退出 |
| Pipe 与异常 | 重定向前须显式选 STREAM。业务抛出的 `ProcessException` 也先通知一次，钩子重抛时保持同一对象 |
| Socket | IPv4、IPv6 地址族选择正确。关闭后恢复的监听协程不再调用 `accept()`。验证动态端口、端口复用和 Unix 路径清理 |
| 关闭 | 进入清理就通知一次，不要求入口已执行或存在协程。停报失败不跳过通知。业务自行清理资源 |
| 初始化与观测错误 | 登记失败不占用本地资格。成功登记后准备失败保留代次，清理且不进入 `run()`。异常被处理后不强制退出码。原生 Worker 异常由宿主接收 |
| 异步换代 | 新旧 Worker 并存时旧代不能更新新身份。迟到的心跳和关闭通知按组校验 |
| 强杀与连续拉起 | 登记前退出也能回收并通知。按回调返回值决定是否复用原句柄启动，默认不拉起。新代登记仍只占一行 |
| 监管边界 | 回调可覆盖和清除。回调抛错不拉起，重启失败不产生虚假退出。停止和整体关闭优先。只管理本地子进程 |
| 运行查询 | 数字字符串 ID 遵循 PHP 键规则。区分缺失值与实测零，区分 Reporter 固定代次与 Registry 最新代次 |

## 8. 待定项

- `ProcessSupervisor` 的 `start()`、`wait()`、`run()` 如何组合，部分启动失败、等待与关闭期限如何处理。
- `ProcessSupervisor` 的 `stop()`、`restart()`、`shutdown()` 参数和返回值。退出回调签名与是否再次拉起的规则已经确定。
- 默认心跳周期、容量和性能验证、Socket 服务类交付批次，见[设计待定项](design.md#待定项)。
