<?php

declare(strict_types=1);

namespace Weline\Server\Test\Unit\Service;

\defined('DS') || \define('DS', DIRECTORY_SEPARATOR);
\defined('BP') || \define('BP', \rtrim(\dirname(__DIR__, 7), '\\/') . DS);
\defined('APP_PATH') || \define('APP_PATH', BP . 'app' . DS);
\defined('APP_CODE_PATH') || \define('APP_CODE_PATH', APP_PATH . 'code' . DS);
\defined('APP_ETC_PATH') || \define('APP_ETC_PATH', APP_PATH . 'etc' . DS);

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Weline\Framework\App\Env;
use Weline\Server\Service\WorkerResponseMemoryGuard;

/**
 * D-FW-27b 阶段二三件套契约测试（2026-12-06 裁决 dfw27b-stage2-adjudication-20261206.md）。
 *
 * 三态同哲学：
 *  - 纯函数面：斜率估计器四例 + 自适应带矩阵（零斜率退静态/高斜率放大/cap 夹取/
 *    admission≥drain+20MiB 不变式/env 覆盖压制/X=0 回退总阀热生效）；
 *  - 接线契约（source assertion 防回潮）：intent 类落存消费纪律（裁决增补必测）、
 *    DRAIN 前缀族四成员、overflow 转 planned 族、闸内冻结三态、动态带替代 boot 冻结、
 *    env 优先级链（显式覆盖 > 自适应 > 静态 floor）、worker_ssl.php 镜像等价。
 *
 * 时间注入：noteMemorySlopeSample/memorySlopeEstimate 均接受 $now——
 * 斜率测试不依赖真实时钟，数字对账精确到字节。
 */
#[RunTestsInSeparateProcesses]
final class MemoryGuardAdaptiveHeadroomTest extends TestCase
{
    private const MIB = 1048576;
    private const LIMIT_1GIB = 1073741824; // 1 GiB

    /** @var array<string,mixed> setUp 前 $_ENV 快照（仅本测试触碰的键） */
    private array $envBackup = [];

    private const ENV_KEYS = [
        'wls.memory_guard.fiber_drain_headroom_bytes',
        'wls.memory_guard.fiber_restart_headroom_bytes',
        'wls.memory_guard.fiber_admission_headroom_bytes',
        'wls.memory_guard.fiber_headroom_mode',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENV_KEYS as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? null;
            unset($_ENV[$key]);
        }
        WorkerResponseMemoryGuard::resetRetirementIntentForTests();
        WorkerResponseMemoryGuard::resetThresholdCache();
        WorkerResponseMemoryGuard::setFiberHeadroomMode('fixed');
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
        WorkerResponseMemoryGuard::resetRetirementIntentForTests();
        WorkerResponseMemoryGuard::resetThresholdCache();
        parent::tearDown();
    }

    // ==================== 件套一：斜率估计器（纯函数面四例+分解+窗口） ====================

    public function testSlopeMonotonicRiseMatchesAverageRate(): void
    {
        // 单调上涨 1MiB/5s：min 基线=首样本，斜率=平均速率。
        $mib = self::MIB;
        for ($i = 0; $i <= 20; $i++) {
            WorkerResponseMemoryGuard::noteMemorySlopeSample(
                (100 + $i) * $mib,
                (90 + $i) * $mib,
                1000.0 + $i * 5.0
            );
        }
        $est = WorkerResponseMemoryGuard::memorySlopeEstimate(1100.0);
        self::assertEqualsWithDelta($mib / 5.0, $est['slope_real'], 1.0);
        self::assertEqualsWithDelta(100.0, $est['coverage_seconds'], 0.01);
        // shell=real−used 恒 10MiB → slope_shell=0 → 分解全部归 used（live zval 泄漏）。
        self::assertEqualsWithDelta($mib / 5.0, $est['slope_used'], 1.0);
        self::assertEqualsWithDelta(0.0, $est['slope_shell'], 1.0);
    }

    public function testSlopeCompactPullbackIsNeverInflated(): void
    {
        // 真实泄漏率恒 2MiB/s：涨 50s（400→500）→ compact 回落 300 → 同率再涨 50s（300→400）。
        // min 基线=compact 谷底，分子只计谷底后增长而分母是全窗——回落只把斜率估低（保守方向），
        // 精确值 (400−300)/100s = 1MiB/s < 真实 2MiB/s。这是裁决特别批准的设计核心：
        // 自适应系统不因虚高振荡。
        $mib = self::MIB;
        $t = 1000.0;
        // 段一：400→500 @ 2MiB/s（t..t+50）
        for ($i = 0; $i <= 10; $i++) {
            WorkerResponseMemoryGuard::noteMemorySlopeSample((400 + $i * 10) * $mib, 380 * $mib, $t + $i * 5.0);
        }
        // compact 谷底
        WorkerResponseMemoryGuard::noteMemorySlopeSample(300 * $mib, 280 * $mib, $t + 50.0);
        // 段二：300→400 @ 2MiB/s（t+55..t+100）
        for ($i = 1; $i <= 10; $i++) {
            WorkerResponseMemoryGuard::noteMemorySlopeSample((300 + $i * 10) * $mib, 285 * $mib, $t + 50.0 + $i * 5.0);
        }
        $est = WorkerResponseMemoryGuard::memorySlopeEstimate($t + 100.0);
        self::assertEqualsWithDelta(1.0 * $mib, $est['slope_real'], 1.0, '精确公式 (400−300)MiB/100s');
        self::assertLessThan(2.0 * $mib, $est['slope_real'], '回落后估计恒低于真实泄漏率 2MiB/s——保守方向不虚高');
    }

    public function testSlopeInsufficientCoverageWindowYieldsZero(): void
    {
        // 冷启动守卫：覆盖 <60s 恒 0（warmup 合法大块分配不污染斜率，退回静态带）。
        $mib = self::MIB;
        WorkerResponseMemoryGuard::noteMemorySlopeSample(100 * $mib, 90 * $mib, 1000.0);
        WorkerResponseMemoryGuard::noteMemorySlopeSample(140 * $mib, 130 * $mib, 1030.0);
        $est = WorkerResponseMemoryGuard::memorySlopeEstimate(1030.0);
        self::assertSame(0.0, $est['slope_real']);
        self::assertEqualsWithDelta(30.0, $est['coverage_seconds'], 0.01);
        self::assertSame(2, $est['samples']);
    }

    public function testSlopeWarmupSpikeAbsorbedByMinBaseline(): void
    {
        // warmup 尖峰（t+5/t+10 冲到 800MiB，opcache 填充/词典预热）后回归 +1MiB/5s：
        // 尖峰值高于首尾，不参与 min 基线也不进分子——斜率反映尖峰后区制而非尖峰本体。
        $mib = self::MIB;
        WorkerResponseMemoryGuard::noteMemorySlopeSample(800 * $mib, 700 * $mib, 1005.0);
        WorkerResponseMemoryGuard::noteMemorySlopeSample(750 * $mib, 650 * $mib, 1010.0);
        for ($i = 0; $i <= 18; $i++) {
            WorkerResponseMemoryGuard::noteMemorySlopeSample(
                (200 + $i) * $mib,
                (190 + $i) * $mib,
                1015.0 + $i * 5.0
            );
        }
        $est = WorkerResponseMemoryGuard::memorySlopeEstimate(1105.0);
        // min=200（尖峰后首个样本），last=218，elapsed=100 → 18MiB/100s ≈ 1MiB/5s 区制速率。
        self::assertEqualsWithDelta(18 * $mib / 100.0, $est['slope_real'], 1.0, '尖峰后区制速率');
        self::assertLessThan($mib, $est['slope_real'], '绝不反映 warmup 尖峰（~110MiB/s 瞬时）');
    }

    public function testSlopeShellDecomposition(): void
    {
        // shell 与 real 同涨（allocator 碎片型泄漏）：used 分解趋零。
        $mib = self::MIB;
        for ($i = 0; $i <= 20; $i++) {
            // real 涨 2MiB/5s，used 只涨 1MiB/5s → shell 涨 1MiB/5s
            WorkerResponseMemoryGuard::noteMemorySlopeSample(
                (100 + 2 * $i) * $mib,
                (90 + $i) * $mib,
                1000.0 + $i * 5.0
            );
        }
        $est = WorkerResponseMemoryGuard::memorySlopeEstimate(1100.0);
        self::assertEqualsWithDelta(2 * $mib / 5.0, $est['slope_real'], 2.0);
        self::assertEqualsWithDelta($mib / 5.0, $est['slope_shell'], 2.0);
        self::assertEqualsWithDelta($mib / 5.0, $est['slope_used'], 2.0, 'slope_used = real − shell');
    }

    public function testSlopeWindowTrimsAncientSamples(): void
    {
        // 窗 300s：估计时点 400 → cutoff=100，t<100 的古段（1.25MiB/5s 高速率）整体裁出，
        // 只剩 t=295..400 的近段（1MiB/5s）参与估计。
        $mib = self::MIB;
        for ($i = 0; $i <= 19; $i++) {
            WorkerResponseMemoryGuard::noteMemorySlopeSample(
                (int)((100 + $i * 1.25) * $mib),
                (int)((90 + $i * 1.25) * $mib),
                0.0 + $i * 5.0
            );
        }
        for ($i = 0; $i <= 21; $i++) {
            WorkerResponseMemoryGuard::noteMemorySlopeSample(
                (200 + $i) * $mib,
                (190 + $i) * $mib,
                295.0 + $i * 5.0
            );
        }
        $est = WorkerResponseMemoryGuard::memorySlopeEstimate(400.0);
        self::assertEqualsWithDelta($mib / 5.0, $est['slope_real'], 2.0, '古段裁出窗口后只剩近段速率');
        // 对照：若古段未裁，min=100MiB 会把斜率抬到 ~(221−100)/105 ≈ 1.15MiB/s——
        // 断言值 0.2MiB/s 本身就是裁剪生效的证据。
    }

    // ==================== 件套二：自适应带矩阵 ====================

    public function testAdaptiveDrainZeroSlopeDegradesToStaticBand(): void
    {
        self::assertSame(
            45 * self::MIB,
            WorkerResponseMemoryGuard::adaptiveDrainHeadroomBytesForLimit(self::LIMIT_1GIB, 0.0),
            '零斜率退回静态带（fixed 45MiB）'
        );
        self::assertSame(
            10 * self::MIB,
            WorkerResponseMemoryGuard::adaptiveRestartHeadroomBytesForLimit(self::LIMIT_1GIB, 0.0),
            'restart 零斜率退回静态带（fixed 10MiB）'
        );
    }

    public function testAdaptiveDrainHighSlopeAmplifiesByLeadTime(): void
    {
        // 28MiB/min 泄漏（生产观测斜率）：band = slope×600s = 280MiB——
        // real≈744MiB 即触发，为翻牌全窗让出 10 分钟余生。
        $slope = 28 * self::MIB / 60.0;
        self::assertSame(
            (int)\ceil($slope * 600.0),
            WorkerResponseMemoryGuard::adaptiveDrainHeadroomBytesForLimit(self::LIMIT_1GIB, $slope)
        );
        // restart 带 X×0.25 派生 = 70MiB（与 drain 拉开量级差，OOM 贴身兜底语义）。
        self::assertSame(
            (int)\ceil($slope * 600.0 * 0.25),
            WorkerResponseMemoryGuard::adaptiveRestartHeadroomBytesForLimit(self::LIMIT_1GIB, $slope)
        );
    }

    public function testAdaptiveDrainCapClampsToLimitFraction(): void
    {
        $cap = (int)\floor(self::LIMIT_1GIB * 0.35);
        self::assertSame(
            $cap,
            WorkerResponseMemoryGuard::adaptiveDrainHeadroomBytesForLimit(self::LIMIT_1GIB, 10.0 * self::MIB),
            'drain 带 cap=limit×35%'
        );
        self::assertSame(
            (int)\floor(self::LIMIT_1GIB * 0.10),
            WorkerResponseMemoryGuard::adaptiveRestartHeadroomBytesForLimit(self::LIMIT_1GIB, 10.0 * self::MIB),
            'restart 带 cap=limit×10%（防小预算反超 drain）'
        );
    }

    public function testAdmissionInvariantDrainBandPlus20MiB(): void
    {
        // 高斜率：admission = drain(280MiB) + 20MiB——drain 触发前准入已关，
        // 「drain 期禁新 admit」由余量关系自然达成。
        $slope = 28 * self::MIB / 60.0;
        $drain = WorkerResponseMemoryGuard::adaptiveDrainHeadroomBytesForLimit(self::LIMIT_1GIB, $slope);
        self::assertSame(
            $drain + 20 * self::MIB,
            WorkerResponseMemoryGuard::adaptiveAdmissionHeadroomBytesForLimit(self::LIMIT_1GIB, $slope)
        );
        // 零斜率：max(50MiB 静态, 45+20) = 65MiB——不变式 floor 即已收紧准入。
        self::assertSame(
            65 * self::MIB,
            WorkerResponseMemoryGuard::adaptiveAdmissionHeadroomBytesForLimit(self::LIMIT_1GIB, 0.0)
        );
    }

    public function testExplicitEnvOverrideSuppressesAdaptive(): void
    {
        // 优先级链（裁决约束）：显式 env 覆盖 > 自适应 > 静态 floor——
        // 显式覆盖是运维的紧急手，压一切自动行为。
        $_ENV['wls.memory_guard.fiber_drain_headroom_bytes'] = (string)(60 * self::MIB);
        $slope = 28 * self::MIB / 60.0;
        self::assertSame(
            60 * self::MIB,
            WorkerResponseMemoryGuard::adaptiveDrainHeadroomBytesForLimit(self::LIMIT_1GIB, $slope),
            '显式 drain 覆盖压自适应放大'
        );

        $_ENV['wls.memory_guard.fiber_restart_headroom_bytes'] = (string)(15 * self::MIB);
        self::assertSame(
            15 * self::MIB,
            WorkerResponseMemoryGuard::adaptiveRestartHeadroomBytesForLimit(self::LIMIT_1GIB, $slope),
            '显式 restart 覆盖压自适应放大'
        );
    }

    public function testPercentModeInvariantNeverUndershootsAdaptiveBase(): void
    {
        // percent 分支 max(capped, base)：推导阈不得压穿自适应不变式
        //（ admission ≥ drain+20MiB）。小预算下 percent 推导（30%×256MiB=76.8MiB）
        // 低于 base（300MiB）时必须保住 base。
        WorkerResponseMemoryGuard::setFiberHeadroomMode('percent');
        WorkerResponseMemoryGuard::setPressureMemoryLimitBytes(256 * self::MIB);
        $base = 300 * self::MIB;
        self::assertSame(
            $base,
            WorkerResponseMemoryGuard::admissionHeadroomThresholdBytesForConcurrency($base, 4)
        );
    }

    // ---------- X=0 回退总阀热生效（裁决约束3：回退预案不是纸上装饰） ----------

    public function testDrainAdaptiveLeadZeroIsHotEffectiveKillSwitch(): void
    {
        $envPath = Env::path_ENV_FILE;
        $original = \is_file($envPath) ? (string)\file_get_contents($envPath) : "<?php return [];";
        $slope = 28 * self::MIB / 60.0;
        $staticBand = 45 * self::MIB;
        try {
            // 先证自适应生效（无 env 键 = 默认 X=600s）。
            $this->writeEnvContentHot("<?php return [];\n");
            self::assertSame(
                (int)\ceil($slope * 600.0),
                WorkerResponseMemoryGuard::adaptiveDrainHeadroomBytesForLimit(self::LIMIT_1GIB, $slope),
                '默认 X=600s 自适应生效'
            );

            // 热写 X=0（生产运维热路径同款：改文件 + reload，无需重启进程）。
            $this->writeEnvContentHot(<<<'PHP'
<?php return [
    'wls' => [
        'memory_guard' => [
            'drain_adaptive_lead_sec' => 0,
        ],
    ],
];
PHP);
            self::assertSame(
                0.0,
                WorkerResponseMemoryGuard::adaptiveDrainLeadSeconds(),
                'X=0 读入'
            );
            self::assertSame(
                $staticBand,
                WorkerResponseMemoryGuard::adaptiveDrainHeadroomBytesForLimit(self::LIMIT_1GIB, $slope),
                'X=0 自适应整体关闭退回静态带（drain）'
            );
            self::assertSame(
                10 * self::MIB,
                WorkerResponseMemoryGuard::adaptiveRestartHeadroomBytesForLimit(self::LIMIT_1GIB, $slope),
                'X=0 退回静态带（restart）'
            );

            // 再热写回 X=300：自适应恢复且按新 X 计——证明「热生效」双向成立。
            $this->writeEnvContentHot(<<<'PHP'
<?php return [
    'wls' => [
        'memory_guard' => [
            'drain_adaptive_lead_sec' => 300,
        ],
    ],
];
PHP);
            self::assertSame(
                (int)\ceil($slope * 300.0),
                WorkerResponseMemoryGuard::adaptiveDrainHeadroomBytesForLimit(self::LIMIT_1GIB, $slope),
                'X 热改 300s 即时按新值计'
            );
        } finally {
            $this->writeEnvContentHot($original);
        }
    }

    /**
     * 热写 env.php + 热生效重载。CLI opcache 对已 include 的 env.php 按 revalidate_freq
     * 提供陈腐编译（实证：裸 reload 拿不到新内容）——必须 clearstatcache + opcache_invalidate
     * 才构成「文件改写即生效」的热路径真相。
     */
    private function writeEnvContentHot(string $content): void
    {
        $envPath = Env::path_ENV_FILE;
        \file_put_contents($envPath, $content);
        \clearstatcache(true, $envPath);
        if (\function_exists('opcache_invalidate')) {
            @\opcache_invalidate($envPath, true);
        }
        Env::getInstance()->reload();
    }

    // ==================== 件套三：退役族/排水窗/意向恒拒（纯函数面） ====================

    public function testMemoryClassRetirementReasonPrefixFamily(): void
    {
        // 四成员族（裁决批准）：前缀语义——intent reason 携带 :worker=N 后缀，精确匹配会漏。
        foreach ([
            'zend_mm_ratchet',
            'zend_mm_ratchet:worker=3,used=900.0MB,real=980.0MB',
            'fiber_output_buffer_overflow',
            'fiber_output_buffer_overflow:worker=2',
            'memory_pressure_drain',
            'memory_pressure_restart:worker=1,memory=950.0MB',
        ] as $memoryClass) {
            self::assertTrue(
                WorkerResponseMemoryGuard::isMemoryClassRetirementReason($memoryClass),
                $memoryClass . ' 必须判内存类'
            );
        }
        foreach ([
            'request_quarantine',
            'request_quarantine:worker=1,reason=request_fiber_resume_failure',
            'request_fiber_initial_capture_failure',
            'max_requests_recycle:worker=1',
            'memory_pressure', // 裸 token 无下划线尾，非 drain/restart 通道产物
            '',
        ] as $other) {
            self::assertFalse(
                WorkerResponseMemoryGuard::isMemoryClassRetirementReason($other),
                ($other === '' ? '(empty)' : $other) . ' 不得判内存类'
            );
        }
    }

    public function testDrainTimeoutMemoryClassFloor120OthersCap10(): void
    {
        // 内存族排水窗统一 max(120)——与在途归零上限对齐，消灭剪刀差。
        foreach (['zend_mm_ratchet', 'fiber_output_buffer_overflow', 'memory_pressure_drain', 'memory_pressure_restart'] as $reason) {
            self::assertSame(120, WorkerResponseMemoryGuard::drainTimeoutSecondsForReason($reason, 30), $reason);
        }
        // 已有更大窗不缩（max 语义）。
        self::assertSame(300, WorkerResponseMemoryGuard::drainTimeoutSecondsForReason('zend_mm_ratchet', 300));
        // 非内存族保持 min(10) 硬窗。
        self::assertSame(10, WorkerResponseMemoryGuard::drainTimeoutSecondsForReason('request_fiber_resume_failure', 30));
        self::assertSame(5, WorkerResponseMemoryGuard::drainTimeoutSecondsForReason('request_boundary_failure', 5));
    }

    public function testShouldRestartDrainAfterResponseDedupCoversMemoryClass(): void
    {
        // 排水中内存类重复意向不得重启排水时钟（去重判定扩族——与 ratchet 同一道理）。
        foreach (['zend_mm_ratchet', 'fiber_output_buffer_overflow', 'memory_pressure_drain'] as $reason) {
            self::assertFalse(
                WorkerResponseMemoryGuard::shouldRestartDrainAfterResponse($reason, true),
                $reason . ' 排水中不得重启'
            );
            self::assertTrue(
                WorkerResponseMemoryGuard::shouldRestartDrainAfterResponse($reason, false),
                $reason . ' 未排水照常发起'
            );
        }
        // 非内存族排水中重复仍重启（存量语义不动）。
        self::assertTrue(WorkerResponseMemoryGuard::shouldRestartDrainAfterResponse('request_fiber_resume_failure', true));
    }

    public function testRetirementIntentNoteIsLifetimeAndRejectIsQueueSemantics(): void
    {
        self::assertFalse(WorkerResponseMemoryGuard::retirementIntentNoted());
        WorkerResponseMemoryGuard::noteRetirementIntent();
        self::assertTrue(WorkerResponseMemoryGuard::retirementIntentNoted());

        // 阶段一：仅发出回收意向、仍在 await_master 等接班 Worker 时就绪期间，继续正常接客（否则开监听却拒新产生 43s+ 503 窗口）。
        $intentGate = WorkerResponseMemoryGuard::evaluateAdmissionMemoryGate(true, 2);
        self::assertTrue($intentGate['admit'], 'await_master 意向等待期必须继续正常服役');

        // 阶段二：进入正式排水（收到 TYPE_DRAIN/关闭监听）后，终生拒新且保持队列语义 critical=false。
        WorkerResponseMemoryGuard::noteRetirementDrainEnforced();
        $gate = WorkerResponseMemoryGuard::evaluateAdmissionMemoryGate(true, 2);
        self::assertFalse($gate['admit'], '正式排水后 admission 恒拒');
        self::assertFalse($gate['critical'], '队列等待语义（critical=false）非硬失败');
        self::assertSame('retirement_draining', $gate['reason']);
        self::assertFalse($gate['compacted'], '已判死 worker 不为拒收再做 STW 回收');

        // 终生语义：排水标志一经置位再评估仍恒拒（不存在回心转意）。
        $gate2 = WorkerResponseMemoryGuard::evaluateAdmissionMemoryGate(true, 0);
        self::assertFalse($gate2['admit']);
        self::assertSame('retirement_draining', $gate2['reason']);
    }

    public function testCapacityStatusScalarsExposeAdaptiveWitnessKeys(): void
    {
        WorkerResponseMemoryGuard::noteRetirementIntent();
        $scalars = WorkerResponseMemoryGuard::capacityStatusScalars();
        foreach ([
            'slope_real_bytes_per_sec',
            'slope_shell_bytes_per_sec',
            'slope_used_bytes_per_sec',
            'slope_coverage_seconds',
            'warm_real_baseline_bytes',
            'warm_used_baseline_bytes',
            'retirement_intent_noted',
            'adaptive_drain_headroom_bytes',
            'adaptive_restart_headroom_bytes',
        ] as $key) {
            self::assertArrayHasKey($key, $scalars, 'capacityStatusScalars 缺见证键 ' . $key);
        }
        self::assertSame(1, $scalars['retirement_intent_noted']);
    }

    public function testWarmBaselineCapturesUsedAlongsideReal(): void
    {
        self::assertNull(WorkerResponseMemoryGuard::warmRealBaselineBytes());
        self::assertNull(WorkerResponseMemoryGuard::warmUsedBaselineBytes());
        WorkerResponseMemoryGuard::noteWarmHeapBaseline(50 * self::MIB, 40 * self::MIB);
        self::assertSame(50 * self::MIB, WorkerResponseMemoryGuard::warmRealBaselineBytes());
        self::assertSame(40 * self::MIB, WorkerResponseMemoryGuard::warmUsedBaselineBytes());
        // min 语义：更高的 later warm 样本不抬高基线。
        WorkerResponseMemoryGuard::noteWarmHeapBaseline(60 * self::MIB, 55 * self::MIB);
        self::assertSame(50 * self::MIB, WorkerResponseMemoryGuard::warmRealBaselineBytes());
        self::assertSame(40 * self::MIB, WorkerResponseMemoryGuard::warmUsedBaselineBytes());
        // 门槛拒收：shell>24MiB 或 used>96MiB 的样本不是「干净暖态」。
        WorkerResponseMemoryGuard::resetThresholdCache();
        WorkerResponseMemoryGuard::noteWarmHeapBaseline(200 * self::MIB, 100 * self::MIB); // shell=100>24 拒
        self::assertNull(WorkerResponseMemoryGuard::warmRealBaselineBytes());
        WorkerResponseMemoryGuard::noteWarmHeapBaseline(110 * self::MIB, 100 * self::MIB); // used=100>96 拒
        self::assertNull(WorkerResponseMemoryGuard::warmRealBaselineBytes());
    }

    // ==================== 接线契约（source assertion 防回潮） ====================

    private function guardSource(): string
    {
        $source = @\file_get_contents(\dirname(__DIR__, 3) . '/Service/WorkerResponseMemoryGuard.php');
        self::assertIsString($source, 'WorkerResponseMemoryGuard.php unreadable');
        return $source;
    }

    private function workerSource(string $file): string
    {
        $source = @\file_get_contents(\dirname(__DIR__, 3) . '/bin/' . $file);
        self::assertIsString($source, $file . ' unreadable');
        return $source;
    }

    /**
     * 裁决增补必测：intent 类落存消费纪律——首个 DRAIN 消费清空 intent 后，
     * 第二个 DRAIN 按落存类 $memoryDrainLifecycleClass 判定（缺陷③修复核心机制）。
     */
    public function testWorkerPhpDrainClassificationPersistsLifecycleClass(): void
    {
        foreach (['worker.php', 'worker_ssl.php'] as $file) {
            $source = $this->workerSource($file);

            // ① 落存逻辑存在：空类时按 intent reason 分类落存。
            self::assertStringContainsString(
                "if (\$memoryDrainLifecycleClass === '' && \$recycleIntentReason !== '') {",
                $source,
                $file . ': 落存条件缺失'
            );
            self::assertStringContainsString(
                "\$memoryDrainLifecycleClass = \\Weline\\Server\\Service\\WorkerResponseMemoryGuard::isMemoryClassRetirementReason(\$recycleIntentReason)",
                $source,
                $file . ': 落存分类不经 Guard 族判定（同源同表纪律）'
            );

            // ② 消费顺序：落存先于暖门判定（落存类或 intent 双通道）。
            $persistPos = \strpos($source, "\$memoryDrainLifecycleClass = \\Weline\\Server\\Service\\WorkerResponseMemoryGuard::isMemoryClassRetirementReason(\$recycleIntentReason)");
            $judgePos = \strpos($source, "\$isMemoryClassDrain = \$memoryDrainLifecycleClass === 'memory'");
            self::assertNotFalse($persistPos, $file . ': persist missing');
            self::assertNotFalse($judgePos, $file . ': persisted-class judge missing');
            self::assertLessThan((int)$judgePos, (int)$persistPos, $file . ': 落存必须先于判定');

            // ③ 暖门条件用落存类判定而非裸前缀匹配（回潮形态：恢复 str_starts_with 二成员白名单）。
            self::assertStringContainsString(
                'if ($recycleGateWarm && $isMemoryClassDrain) {',
                $source,
                $file . ': 暖门判定未切落存类（restart 升级 DRAIN 将再次坍缩优雅窗）'
            );

            // ④ 闭包 use 列表携带落存类引用（不落则为闭包内副本，落存无效）。
            self::assertStringContainsString(
                '&$memoryDrainLifecycleClass',
                $source,
                $file . ': 闭包 use 缺 &$memoryDrainLifecycleClass'
            );
        }
    }

    public function testWorkerPhpDrainAfterResponseMemoryClassGoesPlannedFamily(): void
    {
        // worker.php 变体（wlsHttpDrainAfterResponseIfRequested）
        $source = $this->workerSource('worker.php');
        $fnPos = \strpos($source, 'function wlsHttpDrainAfterResponseIfRequested(');
        self::assertNotFalse($fnPos, 'wlsHttpDrainAfterResponseIfRequested missing');
        $body = \substr($source, (int)$fnPos, 4200);

        // ① planned 族判定扩为 Guard 族判定（回潮形态：恢复 === 'zend_mm_ratchet' 单点）。
        self::assertStringContainsString(
            '$isMemoryClassReason = \Weline\Server\Service\WorkerResponseMemoryGuard::isMemoryClassRetirementReason($safeReason);',
            $body,
            'planned 族判定未走 Guard 族（overflow 将跌回立即自排水屠戮窗）'
        );
        self::assertStringNotContainsString(
            "\$plannedExitReason = \$safeReason === 'zend_mm_ratchet'",
            $body,
            '回潮：ratchet 单点判定复活'
        );

        // ② 内存族 reason 保持自身前缀（request_quarantine 壳会让 TYPE_DRAIN 分类漏判）。
        $ternaryPos = \strpos($body, '$plannedExitReason = $isMemoryClassReason');
        self::assertNotFalse($ternaryPos, 'plannedExitReason 族分支缺失');
        $quarantinePos = \strpos($body, 'request_quarantine:worker=');
        self::assertNotFalse($quarantinePos, 'request_quarantine 非内存族分支缺失');
        self::assertLessThan(
            (int)$quarantinePos,
            (int)$ternaryPos,
            '内存族分支必须先于 request_quarantine 分支（三元次序）'
        );

        // ③ 内存族两路径（planned + IPC 断连 fallback）同置 retirement intent。
        $notePos = \strpos($body, 'WorkerResponseMemoryGuard::noteRetirementIntent();');
        $plannedPos = \strpos($body, 'if ($isMemoryClassReason && $ipcConnected) {');
        self::assertNotFalse($notePos, 'noteRetirementIntent missing in drain-after-response');
        self::assertNotFalse($plannedPos, 'planned 分支条件未扩族');
        self::assertLessThan((int)$plannedPos, (int)$notePos, '意向置位必须先于 planned 分支（覆盖 fallback 路径）');

        // ssl 变体（wlsDrainAfterResponseIfRequested）同契约
        $ssl = $this->workerSource('worker_ssl.php');
        $sslFnPos = \strpos($ssl, 'function wlsDrainAfterResponseIfRequested(');
        self::assertNotFalse($sslFnPos, 'ssl drain-after-response missing');
        $sslBody = \substr($ssl, (int)$sslFnPos, 4200);
        self::assertStringContainsString(
            'isMemoryClassRetirementReason($safeReason)',
            $sslBody,
            'worker_ssl: planned 族判定未走 Guard 族'
        );
        self::assertStringContainsString(
            'WorkerResponseMemoryGuard::noteRetirementIntent();',
            $sslBody,
            'worker_ssl: 退役意向置位缺失'
        );
    }

    public function testWorkerPhpFrozenGateSkipsRetirementEvaluation(): void
    {
        foreach (['worker.php', 'worker_ssl.php'] as $file) {
            $source = $this->workerSource($file);

            // ① 冻结三态并查（意向本地+global/DRAIN 在途/排水中）。
            $frozenPos = \strpos($source, '$memoryGateFrozen = $memoryRecycleIntentReason !==');
            self::assertNotFalse($frozenPos, $file . ': 冻结判定缺失');
            $frozenBlock = \substr($source, (int)$frozenPos, 500);
            self::assertStringContainsString('$memoryDrainDrainRequested', $frozenBlock, $file . ': 冻结漏 DRAIN 在途态');
            self::assertStringContainsString('$shouldExit', $frozenBlock, $file . ': 冻结漏 shouldExit 态');
            self::assertStringContainsString('$ipcDraining', $frozenBlock, $file . ': 冻结漏 ipcDraining 态');
            self::assertStringContainsString(
                "(string)(\$GLOBALS['wlsWorkerRecycleIntentReason'] ?? '') !== ''",
                $frozenBlock,
                $file . ': 冻结漏 global 意向（ratchet/overflow 通道只写 global——漏查则 await-master 窗内 restart 升级不冻结）'
            );

            // ② 退役评估被冻结闸 guarding（回潮形态：裸 real>=drain 评估复活）。
            // 2026-12-13：准入死带自愈在 real>=drain 之外增加 admission_stall 触发，
            // 但仍必须整体处于冻结闸之后（冻结期只 compact、不退役）。
            self::assertStringContainsString(
                'if (!$memoryGateFrozen && ($memoryRealPercent >= $memoryDrainPercentThreshold || $memoryAdmissionStall)) {',
                $source,
                $file . ': 退役评估未经冻结闸'
            );

            // ③ 冻结期 compact-only 保留（在途 overflow 防线）+ debug 限速。
            self::assertStringContainsString("'frozen_retirement'", $source, $file . ': 冻结期 compact 缺失');
            self::assertStringContainsString('$memoryGateFrozenLoggedAt', $source, $file . ': 冻结 debug 限速缺失');
        }
    }

    public function testWorkerPhpBootFreezeAbolishedAdaptiveBandsRecomputedPerTick(): void
    {
        foreach (['worker.php', 'worker_ssl.php'] as $file) {
            $source = $this->workerSource($file);

            // ① tick 内动态带（斜率喂入+估计+自适应重算）。
            self::assertStringContainsString(
                'WorkerResponseMemoryGuard::noteMemorySlopeSample($currentMemory, $currentMemoryUsed);',
                $source,
                $file . ': 斜率样本喂入缺失'
            );
            self::assertStringContainsString(
                'adaptiveDrainHeadroomBytesForLimit($maxMemoryBytes, $slopeEstimate',
                $source,
                $file . ': drain 带未按 tick 自适应重算'
            );
            self::assertStringContainsString(
                'adaptiveRestartHeadroomBytesForLimit($maxMemoryBytes, $slopeEstimate',
                $source,
                $file . ': restart 带未按 tick 自适应重算'
            );

            // ② boot 冻结废除：静态带函数不得再出现在 worker（boot 一次性算 percent 的回潮形态）。
            self::assertStringNotContainsString(
                'memoryDrainHeadroomBytesForLimit(',
                $source,
                $file . ': 回潮——boot 静态带冻结复活'
            );
            self::assertStringNotContainsString(
                'workerRestartHeadroomBytesForLimit(',
                $source,
                $file . ': 回潮——boot 静态 restart 带复活'
            );

            // ③ 内存意向发出点置位 retirement intent（drain 期禁新 admit 兜底保险）。
            self::assertStringContainsString(
                'WorkerResponseMemoryGuard::noteRetirementIntent();',
                $source,
                $file . ': 内存意向发出点缺 noteRetirementIntent'
            );
        }
    }

    public function testGuardAdmissionRetirementEarlyExitBeforeCompaction(): void
    {
        $source = $this->guardSource();
        $fnPos = \strpos($source, 'function evaluateAdmissionMemoryGate(');
        self::assertNotFalse($fnPos, 'evaluateAdmissionMemoryGate missing');
        $body = \substr($source, (int)$fnPos, 2600);

        $retirePos = \strpos($body, 'if (self::$retirementDrainEnforced) {');
        $compactPos = \strpos($body, 'compactForNewRequestHeadroom');
        self::assertNotFalse($retirePos, 'retirement 早退缺失');
        self::assertNotFalse($compactPos, 'compaction 调用缺失');
        self::assertLessThan(
            (int)$compactPos,
            (int)$retirePos,
            'retirement 早退必须先于 compaction（已判死 worker 不为拒收做 STW 回收）'
        );
        self::assertStringContainsString("'reason' => 'retirement_draining'", $body, 'retirement_draining reason 缺失');
        self::assertStringContainsString("'critical' => false", $body, '队列语义 critical=false 缺失（不得 503）');

        // 准入阈走自适应不变式（回潮形态：直取静态 admissionMemoryHeadroomThresholdBytes）。
        self::assertStringContainsString(
            '$baseThreshold = self::adaptiveAdmissionHeadroomBytesForLimit();',
            $body,
            'admission 阈未走自适应不变式'
        );
    }

    public function testGuardEnvOverridePriorityChainContract(): void
    {
        $source = $this->guardSource();

        // 优先级链（裁决约束2入接线契约）：显式 env/setter 覆盖 > 自适应 > 静态 floor——
        // hasExplicit*Override 早退必须先于斜率自适应项计算。
        foreach (['adaptiveDrainHeadroomBytesForLimit' => 'hasExplicitDrainHeadroomOverride',
                  'adaptiveRestartHeadroomBytesForLimit' => 'hasExplicitRestartHeadroomOverride'] as $fn => $overrideFn) {
            $fnPos = \strpos($source, 'function ' . $fn . '(');
            self::assertNotFalse($fnPos, $fn . ' missing');
            $body = \substr($source, (int)$fnPos, 1100);
            self::assertStringContainsString($overrideFn . '()', $body, $fn . ' 缺显式覆盖检查');
            $overridePos = \strpos($body, 'if (self::' . $overrideFn . '()) {');
            $slopePos = \strpos($body, '$slope = $slopeBytesPerSec');
            self::assertNotFalse($overridePos, $fn . ': 覆盖早退缺失');
            self::assertNotFalse($slopePos, $fn . ': 斜率项缺失');
            self::assertLessThan((int)$slopePos, (int)$overridePos, $fn . ': 覆盖必须先于自适应计算');
        }

        // admission 不变式：max(静态, drain+20MiB)——margin 常量是翻牌窗贡献源①的消灭线。
        self::assertStringContainsString(
            'ADAPTIVE_ADMISSION_MARGIN_BYTES',
            $source,
            'admission margin 常量缺失'
        );
        $admissionFnPos = \strpos($source, 'function adaptiveAdmissionHeadroomBytesForLimit(');
        self::assertNotFalse($admissionFnPos, 'adaptiveAdmission missing');
        self::assertStringContainsString(
            '\max($staticAdmission, $drainBand + self::ADAPTIVE_ADMISSION_MARGIN_BYTES)',
            \substr($source, (int)$admissionFnPos, 700),
            'admission ≥ drain+20MiB 不变式形态改变'
        );

        // X=0 回退总阀：adaptiveDrainLeadSeconds 必须有 lead<=0 → 0 路径。
        $leadFnPos = \strpos($source, 'function adaptiveDrainLeadSeconds(');
        self::assertNotFalse($leadFnPos, 'adaptiveDrainLeadSeconds missing');
        self::assertStringContainsString(
            'if ($lead <= 0.0) {',
            \substr($source, (int)$leadFnPos, 600),
            'X=0 回退总阀路径缺失'
        );
    }

    public function testWorkerSslMirrorParityOfMemoryRetirementSurface(): void
    {
        // worker_ssl.php 是生产 SSL worker 的平行 copy——件套三件套不在此镜像
        // 则生产效果归零（设计改动点总清单只列 worker.php，镜像范围三次批显式声明）。
        $ssl = $this->workerSource('worker_ssl.php');
        foreach ([
            'noteMemorySlopeSample' => '斜率喂入',
            'memorySlopeEstimate()' => '斜率估计',
            '$memoryDrainLifecycleClass' => '落存类',
            '$memoryGateFrozen' => '闸内冻结',
            'noteRetirementIntent' => '意向置位',
            'isMemoryClassRetirementReason' => '族判定',
        ] as $needle => $label) {
            self::assertStringContainsString($needle, $ssl, 'worker_ssl.php 镜像缺 ' . $label);
        }
        // worker_ssl_event.php 已退役（入口 RuntimeException）——不在镜像范围。
        $event = $this->workerSource('worker_ssl_event.php');
        self::assertStringContainsString(
            'WLS event-buffer SSL Worker is retired',
            $event,
            'worker_ssl_event.php 退役声明消失——若重新启用必须补镜像'
        );
    }
}
