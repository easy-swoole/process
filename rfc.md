# EasySwoole Process RFC

**状态：设计冻结**

本文确定组件职责、公开接口、运行语义和验收条件。[独立监管接口](#supervisor-api)见第 7 节。[设计文档](design.md)第 4 节列出[目录与依赖](design.md#dependencies)、[代码定义](design.md#code-definition)和[调用示例](design.md#examples)。公开接口、子类扩展点和 `@internal` 包内接口分别标明。私有实现只说明关键职责。

## 1. 组件目标

`easyswoole/process` 是基于 Swoole 的独立进程组件。业务组件把进程定义交给 `ProcessRegistry`。应用可以把这些定义挂载到 Swoole Server，或把 Registry 交给 `ProcessSupervisor` 独立运行。两条路径共用登记、心跳和查询接口。单个自定义进程也可以脱离 Registry 直接启动。

设计围绕三项可验证的行为展开。

- **空闲常驻。** 加入 Registry 的自定义进程启动后，基类立即采样并按固定 100 ms 周期调度心跳。业务入口可以直接返回，无需创建管道或额外任务来保持存活。
- **换代可识别。** 同一逻辑进程重新登记时沿用 Key、更新代次。即使新旧 Worker 同时存在，也能识别迟到的心跳，观察阻塞和短期内反复拉起。
- **回收责任明确。** Server 托管由 Swoole 负责。独立运行时由 Supervisor 回收自己启动的子进程，业务通过退出回调决定是否再启动。

| 项目 | 约定 |
| --- | --- |
| Composer 包名 | `easyswoole/process` |
| 命名空间 | `EasySwoole\Process` |
| 运行环境 | PHP `^8.2`，`ext-swoole >=6.2.0` |
| 依赖边界 | 仅依赖 PHP 与 Swoole，可独立于主框架运行 |

<a id="design-principles"></a>

### 1.1 设计原则

1. **业务配置的合理性由业务负责。** 组件不主动修正参数，不推测调用者意图。
2. **业务调用顺序由业务负责。** 除非错误顺序会破坏组件自身的数据管理。
3. **信任 Swoole 原生能力。** 对明确失败的操作直接报告，不尝试恢复、补偿或降级。
4. **组件必须维护自身的数据一致性。** 包括 Key 唯一性、代次隔离、进程归属和监管关系。
5. **优先通过结构消除检查。** 能通过职责划分解决的问题，尽量不增加运行时状态和判断。
6. **组件信任符合约定的调用行为。** 调用方重写方法、修改配置或引入额外的协程调度时，须遵守原有调用约定。违反约定的后果由调用方承担。组件不为此增加防御性检查、状态标记、补偿逻辑或额外抽象。

## 2. 注册、观测与监管

`ProcessRegistry` 收集进程定义，提供 Server 挂载、运行时登记和查询。`AbstractProcess` 负责自定义进程入口和清理，`ProcessReporter` 绑定一次成功登记，上报心跳与关闭通知。只有包内的 `Internal\ProcessTable` 直接操作共享表。

**独立监管由公开的 [ProcessSupervisor](#supervisor-api) 负责。** 调用方通过构造函数把 Registry 传给它。Supervisor 读取自定义进程定义，在父进程中管理实际启动的子进程。Registry 不创建或持有 Supervisor，不提供独立启动、等待、停止或重启方法。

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

**两种运行方式共用同一个定义注册开关。** 父进程通过 `addProcess()` 收集并绑定定义。Server 挂载和 Supervisor 首次整体启动都先调用包内的 `closeRegistration()` 关闭注册，再逐个取得句柄并提交或启动。关闭时不遍历定义。单独构造 Supervisor 或取得句柄不会关闭注册。

- 关闭后再添加定义、重复挂载、再次整体启动、切换运行方式或由另一个 Supervisor 接管同一 Registry，均抛出 `LogicException`。即使只成功挂载或启动了一部分，也不重新开放注册。
- 关闭只限制定义集合。查询、`registerCurrent()`、`registerProcess()`、心跳和停报照常执行。重新拉起已有进程时沿用原定义，不再次关闭注册。
- Registry 仅用父进程本地的 `$registrationClosed` 记录定义注册是否关闭。它不保存 Server、运行模式或启动结果，也不冻结配置。详见[注册边界](design.md#registration-boundary)。

**挂载成功只表示 Server 接收了定义。** `Server::addProcess()` 返回编号 `0` 也算成功。返回 `false` 时抛出带失败进程身份的 `RuntimeException`，底层直接抛错时保留原异常。两者均立即中断挂载，不记录已挂载列表、不重试、不回滚。独立启动取得 PID 也不等待子进程登记或业务就绪。若必须等全部进程可用才接单，由业务维护就绪标记。

### 2.3 独立监管与退出决策

独立运行使用专用 CLI 父进程。`ProcessSupervisor` 只管理自己启动且尚未回收的子进程。Server 托管的进程、只向 Registry 登记的原生 Worker 和业务自行启动的其他进程都不在管理范围内。

- **只需启动并等待全部结束**时，调用 `run()`。一次性任务退出后默认不再拉起。
- **需要自行处理父进程信号、延迟拉起或执行其他调度**时，调用 `start()`，由业务循环调用 `wait()` 或 `wait(false)`。
- **需要按退出结果决定是否拉起**时，设置 `onProcessExit()`。两种调用方式使用同一套退出和回收规则。

`onShutDown()` 在子进程清理时执行，强杀时可能缺失。`onProcessExit()` 在父进程实际回收后执行，即使子进程在登记前退出也会通知已设置的回调。详见[独立监管接口](#supervisor-api)和[调用示例](#supervisor-examples)。

## 3. 自定义进程的约定

### 3.1 业务入口与空闲常驻

`AbstractProcess` 只接收一个 `ProcessConfig`。`processId` 和 Socket 子类的监听地址（`socketFile` 或 `host`、`port`）在构造时确定，只提供 Getter。所有配置 Setter 返回 `static`，支持链式调用。

**所有配置须在注册定义或首次获取原生句柄前完成，以先发生者为准。** `addProcess()` 或 `getSwooleProcess()` 任一成功后，再修改任何配置都属于错误用法。普通进程、TCP 和 Unix 进程遵循同一约定。组件不复制或冻结配置，后续修改造成的后果由调用方承担。

**配置检查时机。** `addProcess()` 检查名称和分组。先注册时，在绑定前检查 Pipe 组合。先取句柄时，在创建句柄前检查。任一操作成功后不再复查 Pipe 组合。绕过 Setter 或重写 Getter 导致的问题由调用方负责。

配置 Getter 应同步返回已设置的值。若调用方在读取配置时挂起协程，导致停机清理与入口初始化交错，组件不保证清理后不会继续安装 Pipe 监听或进入 `run()`。

**获取句柄与绑定 Registry 不分先后。** `getSwooleProcess()` 首次调用时创建原生句柄，以后返回同一对象。`addProcess()` 校验并绑定定义，不重建句柄。提前取得句柄时，也应在挂载或启动前完成绑定。调用方不得绕过运行方自行启动已绑定的进程，或将已启动的原生句柄交给 Registry 接管。

[四个业务扩展点](design.md#abstract-process)中，普通业务子类只需实现 `run($arg)`。其余为 `onPipeReadable()`、`onShutDown()` 和 `onException()`。

**底层扩展。** 自定义基类可重写 `heartbeatTick($timerId)` 和 `pipeReadable($process)`。扩展周期心跳时应调用 `parent::heartbeatTick($timerId)`，保留上报与代次失配时撤销定时器的行为。首拍仍由进程入口直接完成。只需读取 Pipe 消息时重写 `onPipeReadable()` 即可。子类自行负责重写逻辑及其异常，组件不会补调被跳过的父类方法。

**调用 `run($arg)` 时，基类将控制权交给业务。** 入口返回只结束本次回调，定时器、协程和 Pipe 回调仍可继续运行。组件不据此触发关闭，也不要求业务调用专用等待方法。业务使用 PHP `exit()` 或原生进程退出方法时遵循 Swoole 的实际行为。若抛出异常，按第 3.3 节处理。直接终止进程时不保证执行清理。

业务可以使用同步循环。长时间占用执行线程会延迟心跳、Pipe 和信号回调，开启协程也需要业务让出执行权。组件不另设线程维持心跳，也不保证阻塞期间及时响应停机。

**Pipe、标准流重定向和可读监听默认都关闭。** `setPipeType()` 只接受整型枚举 `PipeType`，默认 `PipeType::NONE`。重定向要求 `PipeType::STREAM`，可读监听允许 `PipeType::STREAM` 或 `PipeType::DGRAM`。重定向与可读监听互斥。每个 Setter 只修改自己的属性，调用顺序不限。组合冲突时抛出 `InvalidArgumentException`，消息包含进程 Key、进程类型和冲突原因。失败不绑定实例、不占用 Key、不创建句柄，允许修正后重试。详见 [Pipe 组合规则](design.md#pipe-setters)。

`enablePipeEvent = true` 时，基类负责注册和撤销 Pipe 可读监听，将可读事件交给 `onPipeReadable(Swoole\Process $process): void`。业务负责读取、处理 EOF 和错误，可以提前撤销监听。基类不探测对端状态，也不识别业务替换的监听。替换监听的后果由业务承担。需要自行管理事件时，保持 `enablePipeEvent = false`。详见[监听约定](design.md#pipe-review)。

**受管自定义进程强制心跳。** 子进程每次进入原生回调时先调用一次 `memory_reset_peak_usage()`，再登记并立即调用一次 `heartBeat()`。首拍成功后按 `ProcessReporter::HEARTBEAT_INTERVAL_MS`（固定 100 ms）创建周期 Timer，再安装信号、退出和可选 Pipe 回调，最后调用 `run($arg)`。信号处理器生效前进程被终止，按意外退出处理，不保证任何进程内清理回调。

**心跳只用于观测。** 首拍返回 `false` 时跳过 Timer，继续安装回调并调用 `run()`。周期心跳返回 `false` 时只撤销对应 Timer。两者都不触发停机，不干预接单、监听或排空。底层异常按第 3.3 节处理。

注册到 Registry 的普通、TCP 和 Unix 自定义进程共用这一周期，不提供开关或间隔配置。业务需要退出时自行安排，单纯从 `run()` 返回仍会常驻。脱离 Registry 的自定义进程不自动登记或上报，无持续事件时可自然退出。Server 是否重新拉起由宿主决定。

### 3.2 Socket 服务与停机通知

业务使用内置 TCP 或 Unix 服务时，分别继承 `AbstractTcpProcess` 或 `AbstractUnixProcess`，实现 `onAccept()`。两类服务都允许重写 `run()`，需要内置监听时由业务调用 `parent::run($arg)`。完全自行实现 Socket 服务时，直接继承 `AbstractProcess`。

`AbstractSocketProcess` 标记为 `@internal`，仅供上述两类进程复用监听、连接分发和关闭逻辑。业务不应直接继承它。组件不为直接继承内部类的用法增加运行时检查或配置适配，后果由调用方承担。

`TcpProcessConfig` 和 `UnixProcessConfig` 各自直接继承 `ProcessConfig`，独立维护监听参数。TCP 和 Unix 服务都依赖协程，调用方须保持默认的协程设置。组件不拦截 `setEnableCoroutine(false)`，也不自动恢复协程，违规关闭导致的问题由调用方承担。

TCP 和 Unix 子类可重写 `createSocket()`，返回尚未绑定的原生 Socket。共同基类开放 `acceptLoop($asyncCallback)` 和 `handleConnection($client)`，分别用于定制接收循环和单连接处理。调用相应的父类方法可复用默认实现。

**建立监听与接收连接的顺序。** `parent::run($arg)` 建立监听并调用 `onListenReady()` 后返回。子类写在它后面的代码先于第一次 `accept()` 执行。只有整个 `run()` 正常返回且监听仍存在，Socket 基类才进入接收循环。初始化抛错时，即使异常钩子正常返回也不进入循环。

`asyncCallback` 只决定连接的执行方式。默认 `true`，每个连接使用独立协程执行 `onAccept()`。设为 `false` 时在监听协程内串行执行。

- 两类服务的 `backlog` 默认 2048。TCP 使用 IP 字面地址，`host` 含冒号时选择 `AF_INET6`，否则选择 `AF_INET`。组件不解析域名，不额外检查地址、端口、路径或 backlog 的合理性。配置按原值传递，底层自行解释参数。原生操作明确失败时报告错误。
- `accept()` 遇到中断、暂时不可读、连接中止或超时可继续接收。文件描述符、缓冲区或内存耗尽时结束接收循环，异常交给 `onException()`，组件不延迟重试。
- `getSocketServer(): ?Socket` 返回当前持有的原生监听 Socket。监听尚未建立、建立失败或已清空引用时返回 `null`，由业务自行判断。
- `closeSocketServer(): void` 允许子类单独关闭监听，不触发停机、不停止心跳、不关闭已交付的客户端。业务处理初始化或接收循环异常后，自行决定是否调用该方法。组件不会因异常被处理或 `acceptLoop()` 返回而自动关闭监听。
- TCP 的 `reusePort` 默认开启，可显式关闭。端口 `0` 表示动态分配。监听成功后，子类自行调用 `getsockname()` 获取实际地址，配置保留原值。
- Unix Socket 路径由业务保证独占。启动时只清理该路径上残留的 Socket 文件，拒绝删除普通文件、目录和符号链接。正常关闭交给原生 Socket 释放。组件不探测对端、不更改权限、属主、属组或 `umask`。详见[服务约定](design.md#socket-lifecycle)。

**`onShutDown()` 与 `run()` 相互独立。** 首次进入 `cleanup()` 就安排停机通知，即使 `run()` 尚未调用或仍在执行。信号、初始化异常、自然退出和 PHP 退出兜底共用此入口，每次运行最多通知一次。组件依次撤销心跳、移除 Pipe 监听、通知 Reporter 停报。任一步抛错时，后续内部步骤跳过，`finally` 仍调用 `onShutDown()`。

- 回调执行时不保证有活跃事件循环或协程上下文。业务自行判断资源是否初始化、当前能否等待，并负责停止接单、撤销自建事件和排空任务。组件只清理自身资源，允许 Timer 和监听已被释放。
- `AbstractSocketProcess` 的默认 `onShutDown()` 调用 `closeSocketServer()`，先清空监听属性，再关闭原 Socket。被 `close()` 唤醒的 `accept()` 看到空引用时正常结束。`onListenReady()` 或串行 `onAccept()` 恢复后，基类在下一次 `accept()` 前检查监听是否仍存在。覆盖关闭钩子时须调用 `parent::onShutDown()`。业务初始化可能暂停时，业务自行处理停机后是否继续调用 `parent::run()`。
- `shutdownAt` 表示本代上报了关闭通知。进程仍可能在排空。强杀或崩溃时可能完全没有通知。

### 3.3 原始异常与进程身份

**组件在每个独立入口对本次捕获的异常分发一次。** `onListenReady()` 属于 `run()` 初始化阶段。串行和并发的 `onAccept()` 共用独立的连接处理入口。`onException()` 正常返回时结束本次连接回调，监听仍有效就继续接收。钩子重抛时按下述规则传播，异常不会再经过 `run()` 的分发逻辑。已交付的客户端由业务负责关闭。

**首次分发不按异常类型过滤。** 自定义子进程在业务回调中捕获的原始 `Throwable`，包括业务主动抛出的 `ProcessException`，都先交给 `onException(Throwable $throwable): void`。钩子默认重抛，正常返回表示已处理。业务可在 `onAccept()` 内自行隔离单连接错误。未处理的协程异常可能影响整个进程。

**在钩子外层决定是否包装。** 钩子抛出 `ProcessException` 时直接传播同一对象。抛出其他类型时才构造 [ProcessException](design.md#process-exception)，保留原始异常对象作为 `previous`。`getCode()` 原样返回该异常的错误码，整数和字符串均保留原值及类型。该入口不将钩子抛出的异常再交回钩子。

**不同入口之间不对异常对象去重。** 业务自行捕获、转发或重新抛出的异常如果到达另一个独立入口，该入口仍会通知 `onException()`。由此产生的重复通知由业务负责。

**入口准备失败一律中断初始化。** 重置内存峰值、登记、首拍、Timer 或事件安装抛错时，通知异常钩子并保证进入清理，给 `onShutDown()` 一次执行机会，不调用 `run()`。业务处理后正常返回时，组件不强制非零退出码，也不再制造异常。首拍返回 `false` 仍只跳过 Timer。

`ProcessException` 消息首行依次输出 `[ID:…] [Name:…] [Group:…]`、进程类型和 PID，下一行输出原始异常类型及消息。脱离 Registry 运行时，未设置的名称和分组仍保留 `[Name:]` 和 `[Group:]`，详见[异常消息示例](design.md#process-exception)。

组件构造异常消息时统一用 `get_debug_type()` 显示进程和原始异常的类型。匿名类显示 `@anonymous`，省略文件路径和行号。`ProcessException::getProcessClass()` 保留原始类名，`getPrevious()` 保留原始异常对象。

`ProcessException` 仅用于自定义子进程内部。Registry、Supervisor、Reporter 和内部表均不构造它。参数错误用 `InvalidArgumentException`，重复注册、来源冲突和调用时机错误用 `LogicException`。创建资源、安装事件、挂载、启动、发送信号或写表等操作仅返回失败值时，用 `RuntimeException` 报告运行错误。底层直接抛出的异常保留原类型。原生 Worker、业务自行创建的 Timer 和协程由宿主或创建方处理异常。

撤销心跳 Timer、移除 Pipe 监听和关闭监听 Socket 时，组件不检查释放操作的返回值，不重试，也不因返回 `false` 抛出异常。操作直接抛出的异常仍按本节处理。

## 4. 注册与换代

### 4.1 同类可多次注册，同一 Key 只能绑定一个定义

同一进程类可用不同配置注册多次。`ProcessConfig` 构造时确定 Key，通过 `getProcessId()` 读取。名称与分组均为 `string`，配置默认值为 `''`，登记信息保留字符串。两者可重复，不参与查重或授权。

| 字段 | 字节上限 | 自定义进程 | 原生 Worker |
| --- | ---: | --- | --- |
| `processId` | 63 | 构造时校验，省略则自动生成 | 登记时传入稳定 Key |
| `processName` | 256 | `addProcess()` 检查必填和长度 | `registerCurrent()` 检查必填和长度 |
| `processGroup` | 128 | `addProcess()` 检查必填和长度 | `registerCurrent()` 检查必填和长度 |

注册时名称、分组不得为空串或全空白，`"0"` 有效。参数错误抛出 `InvalidArgumentException`，不截断、不占用注册资格。在 Server 进程模式和独立模式下，有名称的自定义进程都在子进程入口直接调用 `cli_set_process_title()`，不按平台分支。返回 `false` 不改变登记名或中断启动。组件不屏蔽 PHP 警告，宿主的错误处理策略仍然生效。

- **注册定义。** 父进程调用 `addProcess($process)`。同一 Registry 按 Key 查重，复用配置、克隆配置或显式指定相同 Key 都拒绝第二次注册。成功注册后直接绑定进程对象，无需反向索引。
- **自定义进程登记。** 子进程入口通过包内 `registerProcess($process)` 登记，直接读取已绑定进程的配置。Key 在配置构造时校验，名称和分组在 `addProcess()` 时校验。登记时不重复校验。
- **原生进程登记。** 宿主用 `registerCurrent()` 提交稳定 Key、名称和分组，由该入口校验三项参数。原生登记不能占用自定义定义的 Key，新增定义也不能占用已登记的原生 Key。冲突时不覆盖原记录。

两条路径都由 Registry 将 Key、名称、分组、当前 PID 和来源封装为包内只读的 `ProcessRegistration`，交给 ProcessTable 分配代次。来源由 `ProcessSource` 枚举表示。登记对象仅用于本次调用，不改变配置的可写性，也不对外暴露。

### 4.2 一张表、一个 Key、一条当前记录

每个 Registry 在 fork 前创建一张 `Swoole\Table`。`processCapacity` 默认 2048，传入非正数抛出 `InvalidArgumentException`。容量由调用方按整个生命周期的不同 Key 数量规划，组件不做容量预算预检，实际写入失败时报告错误。

同一 Registry 生命周期内，`processId + generation` 标识一次成功登记。不同 Key 无启动顺序要求。同一 Key 的启动登记由运行方串行安排。

1. 首次成功登记取得第 1 代。后续合法登记直接递增代次，写入本代 PID 和 `registeredAt`，重置心跳及关闭通知，无需检查旧 PID 是否存活。
2. 仅当共享表登记成功后，Registry 才为当前进程和 Key 设置本地已登记标记，并返回绑定本代的 Reporter。失败不占用资格，调用方可修正参数后再提交。成功后即使 Reporter 已关闭、释放或失效，原进程也不能再次登记。
3. 正常换代或上报进程不符时，心跳返回 `false`。调度方跳过创建或撤销对应 Timer，业务流程照常执行。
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
| `heartBeat()` | 采集时间与内存，按本地采样基线计算延迟。提交成功返回 `true`，已关闭或身份失配返回 `false`，底层错误抛出异常 |
| `shutdown()` | 幂等地停止本地上报，身份匹配时提交关闭通知。不操作 Timer，不删除记录 |

Reporter 只在登记进程内使用。调用方不得克隆、序列化或跨进程传递。Reporter 用 Key 和固定代次标识本次登记，ProcessTable 负责核对实际写入者。

- **登记与查询。** [共享表](design.md#internals)信任登记入口提交的数据。换代时核对来源，查询时按字段组核对代次，不重复检查身份字段的完整性。
- **心跳与停报。** 按 Key 读取登记行，代次和实际 PID 匹配时直接写入各自的字段，不逐次复查名称、分组等信息。代次或 PID 失配时不写入。已登记行缺失时直接报告异常。上报成功只表示本次写入成功。

原生 Worker 由宿主登记、安排首拍和管理 Timer。需要观测初始化耗时时，在业务初始化前立即采样，随后按 `ProcessReporter::HEARTBEAT_INTERVAL_MS` 调度。退出时先清理 Timer，再调用 `shutdown()`。仅登记不会启动 Timer。见[示例 C](design.md#example-c)。

业务自行 fork 的孙进程可通过继承的同一 Registry 以独立 Key 调用 `registerCurrent()`，自行上报和停报。祖父进程可查询这条记录，孙进程的启动、停止和回收由直接父进程负责。详见[孙进程示例](README.md#grandchild)。

### 5.2 保留原始采样，判断留给调用方

首次心跳建立本地时间基线。后续每拍的延迟为 `max(0, 实际间隔毫秒数 − 100)`，并记录本代最大值及首次发生时间。计算使用单调时钟，公开时间戳为 Unix 毫秒，时长为毫秒。Reporter 不从共享表反推上次回调时刻。

每次心跳用 `memory_get_usage(true)` 采集 `memoryUsage`，用 `memory_get_peak_usage(true)` 采集 `memoryPeakUsage`。两者分别表示 PHP 内存管理器向系统申请并保留的内存当前值和峰值，单位为字节，包含暂未使用的空间。两者都不代表整个进程的常驻内存（RSS）。

**峰值的统计起点。** Server 或 Supervisor 托管的自定义进程在每次启动和重新拉起时，由 `AbstractProcess` 在登记前重置当前子进程的 PHP 内存峰值。重置以当前用量为起点，不释放内存。原生 Worker、业务自行 fork 的孙进程和未绑定 Registry 的自定义进程由调用方决定是否重置。Registry 和 Reporter 均不重置峰值。业务再次重置会改变后续上报的统计起点。

有效采样中的 `0` 是实测值。共享表内部用 `-1` 表示可空数值缺失，查询时统一还原为 `null`。心跳和关闭通知的内部代次标记仍用 `0` 表示尚无上报。详见[空值约定](design.md#table-values)。

例如两次心跳实际相隔 10 秒，后一次记录的延迟为 9900 ms。即使之后恢复正常，本代最大延迟仍保留该次观测。

调用方根据最后心跳时间与间隔自行判断逾期，根据相同 Registry、相同 Key 的两次 `generation` 差值观察换代。服务重新启动后由宿主重建比较基线。组件不保存启动历史。频率分析、告警、存活判断和退出分类均由调用方负责。

## 6. 查询、退出与管理

Registry 提供两组查询。定义查询返回父进程注册的自定义进程对象，运行信息查询包含已成功登记的自定义进程和原生进程。

| 查询内容 | 单个进程 | 全部进程 |
| --- | --- | --- |
| 自定义进程对象 | `getProcess($processId)` | `getProcessList()` |
| 进程运行信息 | `getProcessInfo($processId)` | `getProcessInfoList()` |

两个列表都以 `processId` 为索引，遵循 PHP 原生数组键规则。`"0"` 等字符串可能成为整数键，运行信息中的 `processId` 始终是字符串。Bridge 等调用方自行决定序列化格式。

注册后即可取得自定义进程对象。首次成功登记前无运行信息。查询不重复执行注册参数校验。查无记录或 Key 超过 63 字节时，单条查询返回 `null`。列表无记录时返回 `[]`。原生读取抛出的异常向上传递。运行信息逐行校验代次，未取得的可选值返回 `null`。例如首拍延迟为 `null`，下一拍完全准时的延迟为 `0`。存储时的空值编码由组件内部处理。字段见[设计第 4.4 节](design.md#process-registry)。

**查询只反映最后一次成功登记和有效上报。** 强杀且没有继任者时，原 PID 和最后心跳可能长期保留。新 Worker 登记失败时也可能仍显示旧代。Registry 不探测 PID、不确认死亡、不记录退出原因。宿主或独立父进程自行回收并处理退出结果。

独立运行时，`ProcessSupervisor` 按 Key 查找自己已启动且尚未回收的子进程，依据父进程本地句柄和 PID 执行管理操作。共享表只用于观测。即使新进程尚未登记，父进程仍可停止和回收它。跨进程请求、指定代次的控制和目标核验由宿主负责。见[设计第 8 节](design.md#registry-runtime)。

<a id="supervisor-api"></a>

## 7. ProcessSupervisor 独立监管

### 7.1 公开接口

`start()` 负责首次整体启动，`wait()` 每次最多处理一个受管子进程的退出，`run()` 组合两者。`kill()` 单独承担强制停止，`stop()` 始终请求协作退出。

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

构造函数只接收 Registry，`getRegistry()` 返回同一实例。构造不启动子进程、不关闭注册、不安装信号处理器。组件不创建额外的管理进程，也不负责守护进程化。

**管理操作由业务串行执行。** 宿主在监管父进程中串行调用同一个 Supervisor 的启动、回收和控制方法。异步信号处理器只记录请求，等当前操作返回后由主循环处理。业务异步重入造成的后果由业务承担。同步退出回调仍遵守第 7.3、7.4 节的调用约定。

### 7.2 监管权与首次启动

1. `start()` 在专用父进程中读取自定义进程定义。集合为空时抛出 `LogicException`，尚未关闭的注册仍然开放。
2. 调用一次 `closeRegistration()` 关闭注册并记录监管父进程的 PID。此后即使首个句柄创建失败也不恢复注册。重复整体启动、其他 Supervisor 接管同一 Registry 或切换到 Server 挂载都抛出 `LogicException`。
3. 按定义逐个取得原生句柄并调用 `Swoole\Process::start()`。每次成功立即记录 Key、PID 及其对应关系。全部发起后返回，不等登记、首拍或业务就绪，不进入回收循环。
4. 例如 A、B 已启动，C 启动失败，立即抛错，不再启动 D。保留 A、B 的本地监管关系，不自动回滚。调用方可继续回收、整体关闭，或对 C、D 分别调用 `startProcess()`。

监管状态只存在于父进程本地。按 Key 保存尚未回收的 PID 和管理意图，按 PID 反查 Key，另记监管父进程 PID 与整体关闭标记。管理意图使用内部纯枚举 `Internal\ProcessIntent`，取值为 `RESTART`、`STOP` 或 `KILL`。`null` 表示尚无管理请求。定义和原生句柄从 Registry 取得。控制与回收前核对当前实际 PID，子进程不能通过 fork 继承的对象操作兄弟进程。未接管或调用进程不符时抛出 `LogicException`。

**调用方负责每次 fork 的运行环境。** 首次启动、手动启动和回收后重新拉起，都须由专用 CLI 父进程在协程外执行，并确保没有阻止 fork 的 Swoole 异步线程。Supervisor 不检查 SAPI、协程上下文或异步线程状态。违反原生限制可能导致监管父进程直接退出。子进程是否开启协程仍由自己的配置决定。

Swoole 6.2.4 的 [原生启动](https://github.com/swoole/swoole-src/blob/v6.2.4/ext-src/swoole_process.cc#L704-L726)调用 [swoole_fork()](https://github.com/swoole/swoole-src/blob/v6.2.4/src/core/base.cc#L289-L313)，底层遇到系统 fork 失败可能自行等待和重试。组件不另加重试，也不承诺原生调用立即返回。

### 7.3 单次回收与组合运行

| 调用 | 行为 |
| --- | --- |
| `hasChildren()` | 未接管时返回 `false`。接管后仅监管父进程可查询，其他进程调用抛出 `LogicException`。已退出但尚未回收的子进程仍计入 |
| `wait()` 或 `wait(true)` | 阻塞等待，跳过未知 PID，处理一个受管退出后返回 `true` |
| `wait(false)` | 非阻塞回收，同样跳过未知 PID。可连续调用至返回 `false`，处理当前已退出的多个受管子进程 |
| `run()` | 先调用一次 `start()`，随后只要 `hasChildren()` 为真就执行阻塞式 `wait()`。最后一个子进程回收且没有再次启动时正常返回 |

**调用边界。** `wait()` 先校验监管权。若本地集合为空，直接返回 `false`，不调用原生等待。

**未知 PID。** [原生等待](https://github.com/swoole/swoole-src/blob/v6.2.4/ext-src/swoole_process.cc#L358-L374)使用 [waitpid(-1, …)](https://github.com/swoole/swoole-src/blob/v6.2.4/include/swoole_process_pool.h#L114-L118)。若取得未知 PID，退出结果已被消耗，其他回收方无法再取得。Supervisor 不通知、不拉起、不改本地关系，在本次调用内使用原 `$blocking` 参数继续等待。专用父进程只安排一个回收方，混用其他回收机制的后果由调用方承担。

**返回与异常。** 完成一个受管退出的处理即返回 `true`，无论是否重新拉起。原生等待返回 `false` 时保留待回收关系并返回 `false`。若 `run()` 的阻塞等待返回 `false` 且仍有受管子进程，抛出 `RuntimeException`。退出回调或再次启动抛错时直接传播。手动调用 `start()` 后使用 `wait()`，不能再用 `run()` 重复整体启动。

`run()` 不接管父进程的 SIGTERM、SIGCHLD 或事件循环。需要接收外部停机请求时，宿主负责信号调度，并在允许 fork 的父进程上下文中执行非阻塞回收。阻塞等待期间不保证事件回调得到调度。

### 7.4 退出回调与再次启动

`onProcessExit()` 返回当前 Supervisor。仅保留一个同步回调，后一次设置覆盖前一次，传 `null` 清除。回调阻塞会推迟其他子进程回收，业务自行处理。组件不内置重试次数、退避、熔断或延迟任务。

1. 按回收结果中的 PID 找到原定义，保留本次管理意图，移除旧 PID 及 Key 的本地运行关系。不能从复用后的句柄反推已退出的 PID。
2. 若已注册回调，父进程通知一次。参数来自原定义和本次原生回收结果。自然退出、外部强杀、登记前退出、主动停止和整体关闭均适用。
3. 回调正常返回后再核对整体关闭状态和本次管理意图。无显式管理请求时，仅 `true` 请求再启动一次。`false`、未设置或已清除回调均不拉起。退出码、信号和心跳只供业务判断。
4. 再次启动沿用定义、配置、Key、原生句柄和已有 Pipe。仅在取得新 PID 后建立本地关联，新进程登记成功时才递增代次并创建新 Reporter。Pipe 残留消息及其他业务资源由调用方处理。

**退出回调的调用约定。** 业务不得在 `onProcessExit()` 中重入同一 Supervisor 的 `wait()`（含非阻塞形式），也不得调用 `startProcess()` 手动启动当前回调对应的 Key。无显式管理请求时，立即拉起由回调返回 `true`。延迟拉起则返回 `false`，等 `wait()` 返回后再由业务安排启动。组件不检查这两种违规调用，后果由业务承担。回调内仍可查询 `hasChildren()` 或调用 `shutdown()`。

**单独启动。** `startProcess($processId)` 启动本 Registry 已有且当前没有受管子进程的定义，成功返回新 PID。未知定义抛出 `InvalidArgumentException`。适用于回收后按需恢复、延迟拉起或整体启动时尚未启动成功的定义。不会重复注册或重新关闭注册。仍有旧进程待回收或已整体关闭时抛出 `LogicException`。

**故障归属。** 回调抛错时回收仍生效，不执行本次拉起，原异常直接交给调用方。首次和再次启动都只判断 `Swoole\Process::start()` 是否返回 `false`。返回 `false` 时抛出注明操作、Key 和进程类的 `RuntimeException`，底层直接抛错则原样传播。成功时直接使用返回的 PID。没有创建子进程就没有新的退出事件。父进程不包装 `ProcessException`。业务捕获异常后自行决定继续管理还是关闭其余子进程。

### 7.5 停止、强制终止和重启

以下控制方法均不等待退出。向子进程成功发送信号后，仍须通过 `wait()` 回收。父进程只向自己持有的当前有效的正数 PID 发信号，不使用共享表或原生句柄中残留的旧 PID。

| 方法 | 发出的请求 | 回收后如何处理 |
| --- | --- | --- |
| `stop($processId)` | 发送 `SIGTERM`，请求协作退出 | 通知退出回调，忽略拉起请求 |
| `kill($processId)` | 发送 `SIGKILL`，强制终止指定子进程。可将未完成的停止或重启升级为强制停止 | 不保证子进程执行 `onShutDown()`。父进程仍回收、通知，禁止拉起 |
| `restart($processId)` | 发送 `SIGTERM` 并记录重启意图，不并行启动新旧两代 | 旧进程回收且回调正常返回后启动一次，回调返回值不增加次数 |
| `shutdown()` | 进入整体关闭，取消重启，向所有仍需通知的受管子进程发送 `SIGTERM` | 继续回收与通知，禁止任何新启动。可对未退出的指定进程调用 `kill()` |

- **目标和返回值。** 监管父进程的 `stop()`、`kill()` 和 `restart()` 只查本地受管子进程。Key 未知或对应进程已回收时均返回 `false`。恢复已有定义用 `startProcess()`。`true` 表示请求已受理，不能证明退出或重启完成。
- **管理优先级。** 整体关闭优先于单进程决策。对同一次运行，强制停止优先于协作停止，停止优先于显式重启，显式重启优先于回调返回值。`restart()` 后再 `stop()` 只取消重启，不重复发送 `SIGTERM`。已有停止意图时 `restart()` 返回 `false`。同一子进程尚未回收时，已受理的相同请求再次调用返回 `true`，不重复发信号或启动。已强制停止的目标不降级。
- **失败与关闭。** 信号发送失败不删除待回收关系，不将失败请求标记为已送达。底层仅返回失败值时抛出 `RuntimeException`。`shutdown()` 即使个别通知失败也继续尝试其余目标，最后报告首个错误。重复关闭不对已通知的目标重复发信号。组件不设关闭超时、不自动升级为强杀，期限和强制停止由业务决定。

通过 `kill()` 主动终止与外部发送 `SIGKILL` 有不同的拉起语义。前者记录了停止意图，后者若无其他管理意图，由业务退出回调决定是否拉起。

<a id="supervisor-examples"></a>

### 7.6 调用示例

假设 `$registry` 已收集好定义。两个示例分别使用独立的 Registry。详细的业务重启策略见[示例 I](design.md#example-i)。

**直接运行。** 仅常驻消费者请求再次拉起，一次性任务由业务主动退出，回收后不再启动。

```php
use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessSupervisor;

$supervisor = new ProcessSupervisor($registry);
$supervisor->onProcessExit(
    static function (AbstractProcess $process, int $pid, int $code, int $signal): bool {
        return $process->getConfig()->getProcessGroup() === 'consumers';
    }
);
$supervisor->run();
```

**业务管理停机期限。** 宿主的停机事件只设置请求标记。主循环串行执行回收和关闭，只有关闭期间才传入业务判定已超时的 Key。

```php
use EasySwoole\Process\ProcessSupervisor;

$supervisor = new ProcessSupervisor($registry);
$supervisor->start();

$shutdownRequested = false;
$onShutdown = static function () use (&$shutdownRequested): void {
    $shutdownRequested = true;
};

$drain = static function (array $expiredIds = []) use ($supervisor, &$shutdownRequested): bool {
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

宿主将 `$onShutdown` 接到停机事件。未知 PID 不会提前结束本轮回收。`$drain()` 返回 `true` 时，宿主在下一次调度继续回收。`kill()` 成功后也要等待实际退出结果。异常处理和调度间隔由宿主安排。

## 8. 验收重点

| 场景 | 应验证的结果 |
| --- | --- |
| 定义与运行方 | 同类多实例独立管理。名称和分组必填。取得句柄与注册先后均可。两个运行入口共用一次关闭注册的机会 |
| 注册关闭 | Supervisor 首次启动因定义集合为空而失败时仍可追加。关闭注册后即使创建句柄、挂载或启动失败，也不可追加或切换运行方。已有定义仍可重新拉起，原生 Worker 可继续登记 |
| 挂载失败 | 编号 `0` 成功。`false` 或抛错立即中断，父进程不包装 `ProcessException`。无重试、回滚或已挂载列表 |
| 强制心跳与停报 | 无 Pipe、空入口时仍按 100 ms 调度。首拍失配仍进入业务，周期失配只撤销心跳。脱离 Registry 且无持续事件时可自然退出 |
| Pipe 与异常 | 注册或首次取句柄时校验最终组合，以先发生者为准，冲突消息包含 Key、类名和原因。每个独立入口对本次捕获的 `ProcessException` 通知一次，钩子重抛时保持同一对象 |
| Socket | IPv4、IPv6 地址族选择正确。关闭前先清空监听属性，被唤醒的协程正常收尾。验证动态端口、端口复用、Unix 路径清理和接收时资源耗尽不重试 |
| 关闭 | 进入清理就通知一次，不要求入口已执行或存在协程。停报失败不跳过通知。业务自行清理资源 |
| 初始化与观测错误 | 登记失败不占用本地资格。成功登记后准备失败保留代次，清理且不进入 `run()`。异常被处理后不强制退出码。原生 Worker 异常由宿主接收 |
| 异步换代 | 新旧 Worker 并存时旧代不能更新新身份。迟到的心跳和关闭通知按组校验 |
| 强杀与连续拉起 | 登记前退出也能回收并通知。按回调返回值决定是否复用原句柄启动，默认不拉起。新代登记仍只占一行 |
| 监管归属与部分启动 | 中途失败保留已启动的子进程，允许单独启动缺失的定义。子进程继承的对象不能控制兄弟进程 |
| 监管查询 | `hasChildren()` 接管前为假，接管后子进程调用抛错。回收最后一个子进程后，退出回调内查询为假 |
| 等待与退出 | 两种等待均跳过未知 PID，每次最多处理一个受管退出。非阻塞无结果时仍可能有子进程。最后一个退出且未重启后 `run()` 返回，阻塞等待中断且仍有子进程时抛错并保留关联 |
| 退出决策 | 回调可覆盖和清除。回调抛错不拉起，重启失败不产生虚假退出。显式重启与回调同时要求启动时只执行一次 |
| 停止与强杀 | 无受管目标时停止、强杀和重启均返回 `false`。协作停止可升级为 `kill()`。主动强杀不再拉起，外部强杀按退出回调决定。重复请求不重发，停止取消待执行的重启，旧 PID 回收后不再使用 |
| 整体关闭 | 关闭期间仍能强制停止指定目标并继续回收。个别通知失败不妨碍通知其他目标。回调内发起关闭后，即使返回 `true` 也不得重新启动 |
| 运行查询 | 数字字符串 ID 遵循 PHP 键规则。区分缺失值与实测零，区分 Reporter 固定代次与 Registry 最新代次 |

## 9. 实现验证与交付

- 通过真实子进程验证父进程信号调度、阻塞等待被中断、同一句柄重复启动、批量退出回收以及停止升级为强制终止。覆盖目标 PHP 和 Swoole 版本。
- 固定周期下的采样开销、容量、Socket 服务和进程标题的跨平台验证见[实现验证与交付](design.md#implementation-validation)。
