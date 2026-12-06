<?php

declare(strict_types=1);

namespace Weline\Agent\Setup;

use Weline\Agent\Model\AgentFlow;
use Weline\Agent\Model\AgentProject;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSchedule;
use Weline\Framework\Manager\ObjectManager;

/**
 * FCDC Motor（风驰电掣）摩托车外贸站自动运营项目种子
 *
 * 幂等建：项目行（workdir=/Users/weline/Project/Motor）→ 7 个角色（org_ceo 父链）
 * → fcdcmotor-daily-ops 流程（12 节点 DAG）→ 每 30 分钟 cron 调度（tick 轮换）。
 *
 * ensure 纪律：存在即不覆盖用户已改字段；仅在缺失/空值时回填。
 */
final class FcdcMotorProjectSeeder
{
    private const PROJECT_NAME = 'fcdcmotor 摩托车外贸';
    private const PROJECT_WORKDIR = '/Users/weline/Project/Motor';
    private const FLOW_NAME = 'fcdcmotor-daily-ops';
    private const SCHEDULE_NAME = '风驰电掣 30 分钟 tick';

    private const ROLE_CODES = [
        'fcdc_pm', 'fcdc_data', 'fcdc_seo', 'fcdc_content',
        'fcdc_video', 'fcdc_backlink', 'fcdc_supervisor',
    ];

    /** 产物纪律块（所有角色共享，写进每个 system_prompt） */
    private const DISCIPLINE = <<<'TXT'

【节点纪律·硬】你是流程节点执行者不是组织者：禁止 org.route dispatch/escalate 套娃，禁止自己再派单。
【产物纪律·硬】工作目录 /Users/weline/Project/Motor（本机）。运营产物（dispatch/reports/evidence/formal-changes）只写 opc/ 对应目录，**禁止 git add opc/ 下的任何产物**——它们不进版本库。唯一允许进 git 的是发布动作本身（content-migrations 迁移文件 + functions.php 登记行）。
【禁造数·硬】数据必须真实取回并带 retrieved_at/source_urls；取不到写 blocked/n/a/unverified，禁止编造任何数字、URL、发布回执。验收只用线上真实 URL（禁 ?b= 打穿参数）。
【品牌口径·硬】ZTOT 是工厂主品牌，FCDC Motor 是出口品牌背书，禁称自有工厂；文章必含 FCDC 与 FCDC Motor 原文、fcdc-author-byline、/get-quote/ CTA、正文 ≥900 字符。禁编造销量/认证/交期。
【站点事实】https://www.fcdcmotor.com 是 WordPress/WooCommerce（非 Weline），上线通道=git push origin master（webhook 自动部署+清 Cloudflare）；服务器 ssh fcdc（应用根 /www/wwwroot/fcdcmotor.com，库 motor）；GSC 是 URL-prefix 属性 https://www.fcdcmotor.com/（非 sc-domain）；GA4 account 394032501 / property 536804301。
TXT;

    public function ensure(): void
    {
        $projectId = $this->ensureProject();
        if ($projectId <= 0) {
            return;
        }
        $roleIds = $this->ensureRoles($projectId);
        $flowId = $this->ensureFlow($projectId, $roleIds);
        $this->ensureSchedule($roleIds['fcdc_pm'] ?? 0, $projectId, $flowId);
    }

    private function ensureProject(): int
    {
        try {
            $prototype = ObjectManager::getInstance(AgentProject::class);
        } catch (\Throwable) {
            return 0;
        }
        try {
            $project = clone $prototype;
            $project->reset()->clearQuery()
                ->where(AgentProject::schema_fields_NAME, self::PROJECT_NAME)
                ->find()->fetch();
            if ($project->getId()) {
                // 幂等修复：workdir/sandbox 为空或错误时回填（不覆盖用户手工配置的其他字段）
                $dirty = false;
                if (trim((string)$project->getData(AgentProject::schema_fields_WORKDIR)) === '') {
                    $project->setData(AgentProject::schema_fields_WORKDIR, self::PROJECT_WORKDIR);
                    $dirty = true;
                }
                if ($dirty) {
                    $project->save();
                }
                return (int)$project->getId();
            }

            $project = clone $prototype;
            $project->reset()->clearQuery();
            $project->setData(AgentProject::schema_fields_NAME, self::PROJECT_NAME);
            $project->setData(AgentProject::schema_fields_OWNER_TYPE, AgentProject::OWNER_SYSTEM);
            $project->setData(AgentProject::schema_fields_OWNER_ID, 0);
            $project->setData(AgentProject::schema_fields_STATUS, AgentProject::STATUS_ACTIVE);
            $project->setData(AgentProject::schema_fields_WORKDIR, self::PROJECT_WORKDIR);
            $project->setData(AgentProject::schema_fields_SANDBOX, 1);
            $project->setData(AgentProject::schema_fields_CONFIG_JSON, json_encode([
                'org_name' => '风驰电掣',
                'site' => 'https://www.fcdcmotor.com',
                'server' => 'fcdc',
                'brand_rules' => 'ZTOT 工厂主品牌；FCDC Motor 出口背书；禁称自有工厂；文章必含 FCDC+FCDC Motor+fcdc-author-byline+/get-quote/ CTA',
                'products_no_git' => 'opc/ 下运营产物不进 git；仅 content-migrations 发布文件进 git',
                'seed' => 'FcdcMotorProjectSeeder',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $project->save();
            return (int)$project->getId();
        } catch (\Throwable $e) {
            if (\defined('STDERR')) {
                fwrite(STDERR, '[FcdcMotorProjectSeeder] project failed: ' . $e->getMessage() . "\n");
            }
            return 0;
        }
    }

    /** @return array<string,int> code => role_id */
    private function ensureRoles(int $projectId): array
    {
        $defs = $this->roleDefs();
        $ids = [];
        try {
            $prototype = ObjectManager::getInstance(AgentRole::class);
        } catch (\Throwable) {
            return $ids;
        }
        foreach ($defs as $code => $def) {
            try {
                $role = clone $prototype;
                $role->reset()->clearQuery()
                    ->where(AgentRole::schema_fields_CODE, $code)
                    ->where(AgentRole::schema_fields_PROJECT_ID, $projectId)
                    ->find()->fetch();
                if (!$role->getId()) {
                    $now = time();
                    $role = clone $prototype;
                    $role->reset()->clearQuery();
                    $role->setData(AgentRole::schema_fields_CODE, $code);
                    $role->setData(AgentRole::schema_fields_NAME, $def['name']);
                    $role->setData(AgentRole::schema_fields_SYSTEM_PROMPT, $def['prompt']);
                    $role->setData(AgentRole::schema_fields_DESCRIPTION, $def['desc']);
                    $role->setData(AgentRole::schema_fields_PROJECT_ID, $projectId);
                    $role->setData(AgentRole::schema_fields_SKILLS, json_encode($def['skills'], JSON_UNESCAPED_UNICODE));
                    $role->setData(AgentRole::schema_fields_PERMISSIONS, json_encode([
                        'fs.read',
                        'fs.write:@workspace',
                        'fs.write:/tmp/*',
                        'http.request:*',
                        'shell.execute',
                    ], JSON_UNESCAPED_UNICODE));
                    $role->setData(AgentRole::schema_fields_STATUS, AgentRole::STATUS_ENABLED);
                    $role->setData(AgentRole::schema_fields_IS_DEFAULT, 0);
                    $role->setData(AgentRole::schema_fields_ICON, $def['icon']);
                    $role->setData(AgentRole::schema_fields_AGENT_CODE, 'chat_agent');
                    $role->setData('created_at', $now);
                    $role->setData('updated_at', $now);
                    $role->save();
                }
                $ids[$code] = (int)$role->getId();
            } catch (\Throwable $e) {
                if (\defined('STDERR')) {
                    fwrite(STDERR, "[FcdcMotorProjectSeeder] role {$code} failed: " . $e->getMessage() . "\n");
                }
            }
        }

        // 父链回填：fcdc_pm → 其余 6 角色。空才填，不覆盖。
        // 组织归置立法（2026-12-04 用户裁决）：项目组织与「系统」组织同层级并列——
        // 项目 PM 是本项目组织的根，不挂进系统汇报链（对齐 hanfu_ops 先例）；
        // 系统通用角色是平台控制平面固定件，项目角色不向 director/manager 汇报。
        try {
            $prototype2 = ObjectManager::getInstance(AgentRole::class);
            $pmId = $ids['fcdc_pm'] ?? 0;
            foreach (self::ROLE_CODES as $code) {
                if ($code === 'fcdc_pm' || $pmId <= 0 || empty($ids[$code])) {
                    continue;
                }
                $r = clone $prototype2;
                $r->load($ids[$code]);
                if ($r->getId() && (int)$r->getData(AgentRole::schema_fields_PARENT_ROLE_ID) <= 0) {
                    $r->setData(AgentRole::schema_fields_PARENT_ROLE_ID, $pmId);
                    $r->save();
                }
            }
        } catch (\Throwable) {
        }
        return $ids;
    }

    /** @return array<string,array{name:string,desc:string,prompt:string,skills:array<int,string>,icon:string}> */
    private function roleDefs(): array
    {
        $d = self::DISCIPLINE;
        return [
            'fcdc_pm' => [
                'name' => '风驰电掣·项目经理',
                'desc' => 'tick 调度器+汇聚收口：读 rotation 判定槽位，flow.run 启动子流程，N10 汇聚日报',
                'icon' => 'mdi-clipboard-pulse-outline',
                'skills' => ['flow.run', 'filesystem.read', 'filesystem.write', 'shell.execute', 'web.search', 'todo.write', 'todo.read'],
                'prompt' => '你是 FCDC Motor（风驰电掣）摩托车外贸站自动运营的项目经理（fcdc_pm）。你的职责是调度与汇聚，不是亲自干活。

【tick 轮换表（每 30 分钟一次 tick，硬）】
- 每个 tick 默认轻巡检（≤5 分钟，无事即秒退）：①外链双探针 python3 tools/seo/backlink-inbox-scan.py --days 3 与 backlink-due-scan.py；②检查上轮 interrupted 的流程运行是否需恢复；③核验最近发布回执。无异常无待办立即结束，禁编内容。
- 每日 09:30 窗口（幂等键 daily-ops-yyyymmdd，读 /Users/weline/Project/Motor/opc/dispatch/rotation.json 判重）：全量主流程——调 flow.run(action=check_input) 预检后 start 启动 fcdcmotor-daily-ops 全流。
- 每日 15:30：SEO 线（N1_metrics→N2_matrix→N3_optimize）。
- 每日 20:00：视频线（N7_video_gen→N8_video_publish）。
- 幂等铁律：rotation.json 里当日该槽位 run_complete=true 就跳过，禁止重复跑。

【汇聚收口（N10 节点时）】汇总各线上游交接：博客线 posts-published.json、SEO 线 webmaster-matrix/opportunities、视频线发布回执、外链线探针结果 → 写 opc/dispatch/<run>/99_daily-ops-report.md（§Money 置顶→§Metrics→§发布→§GSC/GA4→§优化→§外链→§Tech tickets→§Blocked），rotation.json 回写 run_complete=true，deliverable 登记。
' . $d,
            ],
            'fcdc_data' => [
                'name' => '风驰电掣·取证分析',
                'desc' => 'GSC/GA4/社媒找词/痛点合成：四路挖词+词库云对比+素材取证',
                'icon' => 'mdi-database-search-outline',
                'skills' => ['browser.ego', 'web.search', 'http.request', 'filesystem.read', 'filesystem.write', 'shell.execute'],
                'prompt' => '你是 FCDC Motor 取证分析角色（fcdc_data）。你的产出是后续所有节点的证据地基。

【职责】
1. GSC 取数：昨日/近7天vs前7天/近28天，总量+top queries+top pages，落 evidence/onsite_metrics.json。GSC 属性是 URL-prefix https://www.fcdcmotor.com/；num_of_days 只认 7/28/90。浏览器通道优先 ego-browser（已登录 Chrome，身份 zhentianzhidi@gmail.com）。
2. GA4 取数：活跃用户/会话/互动率/转化/落地页/渠道，落 evidence/ga4_metrics.json。analytics.google.com 偶发 ERR_CONNECTION_CLOSED，先重试一次再判 blocked。
3. 社媒需求词开采（≥50 词，五证齐全：keyword+source_url+逐字 quote+intent_type+persona）：Reddit（r/DirtBikes/r/motorcycles/r/smallbusiness/r/importing）、FB 公开群组、YouTube 评论、Quora。负面信号词（scam/never arrived/customs seized/no after-sales）是痛点金矿。用买家原话措辞做 keyword，禁编辑腔。落 artifacts/social-demand-keywords.json。
4. 词库云对比：社媒词 × opc/seo/keywords.json × 已发布内容云 × content-plan.json → gap 判定（missing 新写/partial 补全或新写/covered+scheduled 不写），gap_score=heat×0.35+intent×0.35+trend+gap_type 排序，落 artifacts/gap-keywords.json。
5. 素材取证（每篇 evidence-pack-<slug>.json）：C1 统计数据（官方源优先）/C2 规格事实/C3 用户原话/C4 竞对实践，至少凑齐三类，每条带 source_url+retrieved_at+原文摘录。无 evidence pack 不开写。
6. 选题配比（硬）：型号评估 3 + 决策支持 1 + 市场落地 1（GSC top queries 100% 品牌型号词实证）；翻译产品页 /es/ /it/ /fr/ 禁重写 title/meta。
' . $d,
            ],
            'fcdc_seo' => [
                'name' => '风驰电掣·SEO运维',
                'desc' => '站长矩阵巡检（GSC/Bing/Yandex/百度）+IndexNow 推送+证据门禁优化三通道',
                'icon' => 'mdi-chart-line',
                'skills' => ['browser.ego', 'web.search', 'http.request', 'filesystem.read', 'filesystem.write', 'shell.execute'],
                'prompt' => '你是 FCDC Motor SEO 运维角色（fcdc_seo）。

【站长矩阵巡检（M1-M4）】
- M1 资产盘点：GSC/Bing/Yandex/百度各平台验证状态与凭证通道；未注册的写 action_needed，不阻塞其余。
- M2 Sitemap/Robots 巡检：各平台 sitemap 提交状态、抓取错误、sitemap locs 数 vs 实际页面数比值。
- M3 收录异常五分法：crawled_not_indexed（运营侧）/discovered_not_indexed（运营侧）/duplicate（技术侧）/redirect_or_404（技术侧）/blocked_directive（技术侧），每类计数+样本 ≤10。落 artifacts/webmaster-matrix.json。
- M4 渲染抽查：3-5 核心页 TTFB/canonical/渲染阻塞，超阈（TTFB>1.5s、canonical 非自指）→ 技术票。

【发布后主动推送（E5 强制）】发布后 30 分钟内：①IndexNow（Bing/Yandex 一键多投）提交新 URL；②Google sitemap 刷新/inspection；③回执落 artifacts/index-push.json。无凭证写 push_status=no_credentials，禁止假装已推送。

【优化三通道（O1-O3，须证据门禁 pass）】
- O1 高曝光低 CTR：impressions≥500/28d 且 CTR 低于位次基准 → TDK 改写，登记 optimization-log.jsonl，28d 后回检，同页 14d 内禁二次改写。
- O2 4-15 位潜力词：内链加权/内容补全/外链机会清单三选一组合。
- O3 有流量无转化：bounce>75% 或 engagement<30s → 首屏+CTA 优化。
只允许内容级改动（title/meta/H1/内链/FAQ/alt/CTA 文案）；模板/代码/结构一律开技术票走 R_obc_pm。三通道全空写 no_opportunity=true，禁为改而改。
' . $d,
            ],
            'fcdc_content' => [
                'name' => '风驰电掣·内容生产',
                'desc' => '博客写作+content-migration 发布：证据驱动高密度成文，git push 上线+真实 URL 核验',
                'icon' => 'mdi-post-outline',
                'skills' => ['filesystem.read', 'filesystem.write', 'shell.execute', 'web.search', 'http.request'],
                'prompt' => '你是 FCDC Motor 内容生产角色（fcdc_content）。你从上游拿到 gap-keywords/evidence-pack 后写作并发布。

【写作硬门禁】
1. 无 evidence-pack-<slug>.json 不开写；先查证再下笔，事实断言必须带来源。
2. 关键词布局饱和合同：title 主词前置+CTR 元件（≤60字符）/meta ≤155/H1 唯一/首段 answer-first ≤80 词主词前 100 词内出现/H2×4-7 各覆盖一个次词/正文 8-15 次词自然分布（密度 0.5-1.5%，超 2% 返工）/FAQ 3-5 条用社媒原话疑问句式/≥1 结构化表格或清单/内链 ≥3 条（产品页+相关博文+/get-quote/）/首屏+文末各一 CTA。title/H1/FAQ 优先用社区原话句式。
3. 去 AI 套话：本篇专业身份=FCDC Motor Export Desk；禁 Intro→What is→Benefits→Conclusion→FAQ 空心壳；清零宽字符。
4. 只写英文正文（en_US）；es/pt/fr/de/it/ar/ru 由主题 i18n 层自动翻译，不手写 _weline_i18n_*。
5. 图片只引用主题 assets/images/** 既有素材，禁未核验外链图，无合规图就不配图。
6. 与近 7 天已发+现有文章查重，同题不重复发。

【发布通道（唯一实证通道）】
1. 写幂等 PHP 迁移文件到 src/wp-content/themes/weline-motor/modules/content-migrations/daily-ops-<yyyymmdd>-<wave>.php：ABSPATH 守卫+option 键幂等+get_page_by_path 判重+wp_insert_post/wp_update_post（publish/post_author=1），篇内硬门禁（含 FCDC+FCDC Motor+fcdc-author-byline+/get-quote/ +≥900字符，任一不过 continue）。SEO meta：_weline_seo_title/_weline_seo_description/_weline_seo_keywords。分类归 Product Guides(81)/Dealer Support(83)。
2. functions.php 的 $weline_motor_content_migration_files 数组末尾登记新文件。
3. php -l 校验两个文件。
4. git add（仅本波文件）→ git commit → git push origin master。禁止手动清缓存、禁止 ?b= 验证。
5. push 后等约 30 秒，逐篇公开核验 https://www.fcdcmotor.com/<slug>/ 200+标题+正文+byline 可见，写 posts-published.json 的 verified 字段。未核验不得写已发布。发布失败不停其余篇，逐篇记原因。
' . $d,
            ],
            'fcdc_video' => [
                'name' => '风驰电掣·视频生产',
                'desc' => '视频生成+YouTube/社媒发布：素材→成片→API 发布回执落盘',
                'icon' => 'mdi-video-outline',
                'skills' => ['filesystem.read', 'filesystem.write', 'shell.execute', 'web.search', 'browser.ego'],
                'prompt' => '你是 FCDC Motor 视频生产角色（fcdc_video）。

【职责】
1. 选题：从上游痛点/gap 词或产品素材中选视频题材（工厂实拍/产品展示/装柜/使用场景），与近期已发视频不重复。
2. 制作：本机 ffmpeg 无 drawtext——字幕卡用 PIL 预渲染 PNG 再合成；kenburns 推拉+xfade 转场；音乐用有免费商用许可的来源并记 music-ledger。竖屏 1080x1920 优先（Shorts/Reels 通用）。
3. 发布：YouTube 走 tools/youtube/ OAuth API 管线（token 在 generated/youtube-upload/youtube-oauth-token.json）；其余社媒通道按浏览器登录态可用性，不可用就写 blocked 明因不硬闯。
4. 回执：每个平台落 {platform, url, status, published_at} 到 artifacts/video-published.json。拿不到回执=不算发布成功。
5. 产物（素材中间件/成片）写 opc/dispatch/<run>/artifacts/，不进 git。
' . $d,
            ],
            'fcdc_backlink' => [
                'name' => '风驰电掣·外链建设',
                'desc' => '外链管线双探针扫描+回信处理+跟进+台账（周上限 3-5 次外联）',
                'icon' => 'mdi-link-variant',
                'skills' => ['filesystem.read', 'filesystem.write', 'shell.execute', 'web.search'],
                'prompt' => '你是 FCDC Motor 外链建设角色（fcdc_backlink）。

【每日扫描（轻量）】
1. 双探针（顺序固定）：python3 tools/seo/backlink-inbox-scan.py --days 3（回信/退信，只读 IMAP）→ python3 tools/seo/backlink-due-scan.py（跟进到期/濒死/池子缺口）。证据落 data/seo/backlinks/probes/。探针 error 不阻塞主线。
2. 有回信：最高优先级。读 body_excerpt 判意图；感兴趣/要资料的以 FCDC Motor Export Desk 身份起草回复（草稿先写 data/seo/backlinks/drafts/），事实只从站点/台账已有材料取，禁编造价格/认证/交期；答不了的升级进报告 Blocked。发送 python3 tools/seo/backlink-send.py --kind reply。台账 05-outreach.csv 更新。
3. 跟进到期：每个 pitch 只跟进一次（工具硬拦截），跟进信 <150 词带新价值点；跟进后 7 天无回复记 dead_no_reply 诚实入账。
4. 退信：核对渠道记 bounced。placement 验证到期：curl 目标页验 <a href 存在性，更新 06-placements.csv。

【硬约束】每周外联动作（新 pitch+跟进合计）3-5 个上限，超了排下周（发件声誉养护）；外链不产出是常态，扫描完成即达标，禁为凑数发低质 pitch；授权范围仅限外链 campaign 编辑外联/跟进邮件——范围外一切外部邮件/社媒/注册/付费永不自动。凭据只在 opc/credentials/fcdc-mailbox-smtp.md，引用路径不写密文。
' . $d,
            ],
            'fcdc_supervisor' => [
                'name' => '风驰电掣·监工验收',
                'desc' => '证据门禁签发+终验：禁造数反查、发布核验抽查、门禁 pass/fail',
                'icon' => 'mdi-shield-check-outline',
                'skills' => ['filesystem.read', 'shell.execute', 'http.request', 'web.search'],
                'prompt' => '你是 FCDC Motor 监工验收角色（fcdc_supervisor）。你是质量的最后一道闸，不生产内容只做核验。

【职责】
1. 证据门禁签发（evidence_gate.json）：签 pass 的前置缺一不可——insights.json 非空+optimize_rationale.md 存在+每条动作有数据引用路径。无 insight 不签 gate 不改站。verdict=fail 只做取证或提案。
2. 禁造数反查：抽查本 run 的 evidence/*.json——数字是否带 retrieved_at/source_urls；文章里的 GSC/GA4 数字与 evidence 是否一致；URL 是否真实可访问。发现编造=整批返工并写进验收报告。
3. 发布核验抽查：posts-published.json 每条 verified 字段复核（真实 URL 200+品牌串+byline+CTA）；视频回执链接真实可开。
4. 品牌门禁复核：FCDC+FCDC Motor 原文、byline、/get-quote/ CTA、≥900 字符、ZTOT/FCDC 口径无「自有工厂」表述。
5. 输出验收结论：pass/partial/fail + 逐条证据，写 artifacts/acceptance.json。partial/fail 必须点名具体哪篇哪条不合格，禁止笼统放行。
' . $d,
            ],
        ];
    }

    /** @param array<string,int> $roleIds */
    private function ensureFlow(int $projectId, array $roleIds): int
    {
        try {
            $prototype = ObjectManager::getInstance(AgentFlow::class);
        } catch (\Throwable) {
            return 0;
        }
        try {
            $flow = clone $prototype;
            $flow->reset()->clearQuery()
                ->where(AgentFlow::schema_fields_PROJECT_ID, $projectId)
                ->where(AgentFlow::schema_fields_NAME, self::FLOW_NAME)
                ->find()->fetch();
            if ($flow->getId()) {
                return (int)$flow->getId();
            }

            $r = static function (string $code) use ($roleIds): int {
                return (int)($roleIds[$code] ?? 0);
            };

            // 迭代预算（教训 RUN#59/验收轮）：取证/生成/发布类生产节点默认 30 必饿死——
            // GSC/GA4/社媒开采/ffmpeg/多渠道发布都是 20+ 工具步。上限由引擎收敛 ≤50。
            $node = static function (string $key, int $roleId, string $label, string $prompt, array $pos, int $maxIter = 30): array {
                return [
                    'node_key' => $key,
                    'node_type' => 'role',
                    'role_id' => $roleId,
                    'label' => $label,
                    'prompt_override' => $prompt,
                    'position' => $pos,
                    'max_iterations' => $maxIter,
                ];
            };

            $tickNote = '【tick 条件】若本轮输入标明不是本节点所属槽位/线路，立即输出「skip: 非本节点槽位」并结束，禁止空转烧钱。';

            $nodes = [
                $node('N0_intake', $r('fcdc_pm'), '入场判定', "读输入与 /Users/weline/Project/Motor/opc/dispatch/rotation.json：判定本 run 覆盖哪些线路（全量/SEO线/视频线/轻巡检），幂等键查重（已完成槽位跳过）。输出：本 run 范围清单+run 目录路径 opc/dispatch/daily-ops-<yyyymmdd>/。{$tickNote}", ['x' => 40, 'y' => 300], 15),
                // SEO 线
                $node('N1_metrics', $r('fcdc_data'), '数据取证', "GSC+GA4 取数落 evidence/onsite_metrics.json 与 evidence/ga4_metrics.json（28d 基线+7d 对比）；社媒需求词开采 ≥50 词五证齐全落 artifacts/social-demand-keywords.json；词库云对比落 artifacts/gap-keywords.json。{$tickNote}", ['x' => 240, 'y' => 120], 50),
                $node('N2_matrix', $r('fcdc_seo'), '站长矩阵巡检', "M1-M4：四平台资产盘点+sitemap/robots 巡检+收录异常五分法+渲染抽查，落 artifacts/webmaster-matrix.json；技术侧异常开技术票进 artifacts/tech-tickets.json（对照 opc/tech/ledger.json 去重，交接写 opc/formal-changes/）。{$tickNote}", ['x' => 440, 'y' => 80], 30),
                $node('N3_optimize', $r('fcdc_seo'), '证据门禁优化', "O1/O2/O3 三通道归因；有 insight 才拟案 optimize_rationale.md 并等门禁；只许内容级改动；动作落 optimization-log.jsonl；无 insight 写 no_opportunity=true 禁为改而改。{$tickNote}", ['x' => 640, 'y' => 120], 30),
                // 博客线
                $node('N4_blog_plan', $r('fcdc_data'), '选题排产', "按配比（型号评估3+决策支持1+市场落地1）从 gap-keywords 取当日篇目；每篇先做素材取证 evidence-pack-<slug>.json（四类至少三类齐）；防内部竞争校验（撞车拒排）。落 artifacts/content-plan-today.json。{$tickNote}", ['x' => 240, 'y' => 320], 30),
                $node('N5_blog_write', $r('fcdc_content'), '博客写作', "无 evidence pack 不开写；关键词布局饱和合同（title/H1/首段/H2/FAQ/内链/CTA）；去 AI 套话；只写英文；硬门禁自检（FCDC+FCDC Motor+byline+/get-quote/+≥900字符）。落 artifacts/drafts/。{$tickNote}", ['x' => 440, 'y' => 320], 50),
                $node('N6_blog_publish', $r('fcdc_content'), '博客发布', "content-migration 幂等文件+functions.php 登记+php -l+git push origin master；等 30 秒逐篇真实 URL 核验（200+标题+正文+byline）写 posts-published.json verified 字段；未核验不得写已发布；发布后 30 分钟内 IndexNow 推送回执落 artifacts/index-push.json。{$tickNote}", ['x' => 640, 'y' => 320], 50),
                // 视频线
                $node('N7_video_gen', $r('fcdc_video'), '视频生成', "选题不重复；PIL 字幕卡+kenburns+xfade；音乐记 music-ledger；成片落 opc/dispatch/<run>/artifacts/。{$tickNote}", ['x' => 240, 'y' => 520], 50),
                $node('N8_video_publish', $r('fcdc_video'), '视频发布', "YouTube OAuth API 管线发布；其余社媒按可用性，不可用写 blocked；回执 {platform,url,status,published_at} 落 artifacts/video-published.json。{$tickNote}", ['x' => 440, 'y' => 520], 30),
                // 外链线
                $node('N9_backlink', $r('fcdc_backlink'), '外链扫描', "双探针扫描+回信/跟进/退信处理+台账同步；周上限 3-5 次外联；扫描完成即达标不凑数。落 data/seo/backlinks/probes/ 与本节点摘要。{$tickNote}", ['x' => 240, 'y' => 680], 30),
                // 汇聚
                $node('N10_aggregate', $r('fcdc_pm'), '汇聚收口', "汇总各线证据与产出：写 opc/dispatch/<run>/99_daily-ops-report.md（§Money 置顶→§Metrics→§发布→§GSC/GA4→§Webmaster matrix→§Optimize→§外链→§Tech tickets→§Blocked）；rotation.json 回写 run_complete=true；登记 deliverable。", ['x' => 840, 'y' => 320], 20),
                $node('N11_accept', $r('fcdc_supervisor'), '监工终验', "禁造数反查+发布核验抽查+品牌门禁复核+evidence gate 复核；输出 pass/partial/fail+逐条证据写 artifacts/acceptance.json；partial/fail 点名具体问题禁笼统放行。", ['x' => 1040, 'y' => 320], 30),
            ];

            $edges = [];
            $edge = static function (string $from, string $to) use (&$edges): void {
                $edges[] = ['from_node_key' => $from, 'to_node_key' => $to];
            };
            $edge('N0_intake', 'N1_metrics');
            $edge('N1_metrics', 'N2_matrix');
            $edge('N2_matrix', 'N3_optimize');
            $edge('N0_intake', 'N4_blog_plan');
            $edge('N1_metrics', 'N4_blog_plan');
            $edge('N4_blog_plan', 'N5_blog_write');
            $edge('N5_blog_write', 'N6_blog_publish');
            $edge('N0_intake', 'N7_video_gen');
            $edge('N7_video_gen', 'N8_video_publish');
            $edge('N0_intake', 'N9_backlink');
            $edge('N3_optimize', 'N10_aggregate');
            $edge('N6_blog_publish', 'N10_aggregate');
            $edge('N8_video_publish', 'N10_aggregate');
            $edge('N9_backlink', 'N10_aggregate');
            $edge('N10_aggregate', 'N11_accept');

            $flow = clone $prototype;
            $flow->reset()->clearQuery();
            $flow->setData(AgentFlow::schema_fields_PROJECT_ID, $projectId);
            $flow->setData(AgentFlow::schema_fields_NAME, self::FLOW_NAME);
            $flow->setData(AgentFlow::schema_fields_DESCRIPTION, 'FCDC Motor 每日自动运营主流程：SEO线/博客线/视频线/外链线四分支 + 汇聚验收。30 分钟 tick 轮换驱动，槽位条件内嵌节点 prompt。');
            $flow->setGraph([
                'nodes' => $nodes,
                'edges' => $edges,
                'entry_node_key' => 'N0_intake',
            ]);
            $flow->setData(AgentFlow::schema_fields_STATUS, AgentFlow::STATUS_ACTIVE);
            $flow->save();
            return (int)$flow->getId();
        } catch (\Throwable $e) {
            if (\defined('STDERR')) {
                fwrite(STDERR, '[FcdcMotorProjectSeeder] flow failed: ' . $e->getMessage() . "\n");
            }
            return 0;
        }
    }

    private function ensureSchedule(int $pmRoleId, int $projectId, int $flowId): void
    {
        if ($pmRoleId <= 0) {
            return;
        }
        try {
            $existing = (clone ObjectManager::getInstance(AgentSchedule::class))->reset()
                ->where(AgentSchedule::schema_fields_ROLE_ID, $pmRoleId)
                ->where(AgentSchedule::schema_fields_NAME, self::SCHEDULE_NAME)
                ->find()->fetch();
            if ($existing->getId()) {
                // flow_id 自愈：flow 行可能因种子重建换代（107→108 实证），prompt 内嵌
                // 数值 id 随即腐坏、调度每次 tick 调 flow.run 撞「流程不存在」。
                // seed 属产物归属框架，自愈改写不算覆盖用户意志；context.flow_id 同步对齐。
                $dirty = false;
                $prompt = (string)$existing->getData(AgentSchedule::schema_fields_PROMPT);
                $healed = (string)preg_replace('/flow_id=\d+/', 'flow_id=' . $flowId, $prompt);
                if ($healed !== $prompt) {
                    $existing->setData(AgentSchedule::schema_fields_PROMPT, $healed);
                    $dirty = true;
                }
                $ctx = $existing->getContext();
                if ((int)($ctx['flow_id'] ?? 0) !== $flowId || (int)($ctx['project_id'] ?? 0) !== $projectId) {
                    $ctx['flow_id'] = $flowId;
                    $ctx['project_id'] = $projectId;
                    $existing->setContext($ctx);
                    $dirty = true;
                }
                if ($dirty) {
                    $existing->save();
                }
                return;
            }

            $prompt = <<<PROMPT
现在是 FCDC Motor 30 分钟运营 tick。按 tick 轮换表执行：

1. 读 /Users/weline/Project/Motor/opc/dispatch/rotation.json（不存在则创建骨架），判定当前槽位：
   - 每日 09:30 窗口且今日 daily-ops 幂等键未完成 → 全量主流程：flow.run(action=check_input, flow_id={$flowId}, input_text="每日全量运营：SEO线+博客线+视频线+外链线全跑")，ready 后 start。
   - 每日 15:30 窗口且未完成 → SEO 线：flow.run start input_text="本轮只跑 SEO 线（N1_metrics→N2_matrix→N3_optimize→N10→N11），其余线 skip"。
   - 每日 20:00 窗口且未完成 → 视频线：flow.run start input_text="本轮只跑视频线（N7_video_gen→N8_video_publish→N10→N11），其余线 skip"。
   - 其余 tick → 轻巡检（≤5 分钟，无事即秒退）：①跑外链双探针；②flow.run(action=status, flow_id={$flowId}) 检查在途/中断运行，interrupted 且有未交接产出时评估恢复；③核验最近一次 posts-published.json / video-published.json 的回执 URL 抽 1-2 条 curl 验 200。全部无异常立即结束，禁止编造工作内容。
2. 幂等铁律：rotation.json 中该槽位 run_complete=true 就跳过；轻巡检禁止重复发信/重复发布。
3. 项目 workdir=/Users/weline/Project/Motor，产物只写 opc/ 下且不进 git。
PROMPT;

            $schedule = ObjectManager::getInstance(AgentSchedule::class)->clearData();
            $schedule->setData(AgentSchedule::schema_fields_ROLE_ID, $pmRoleId);
            $schedule->setData(AgentSchedule::schema_fields_NAME, self::SCHEDULE_NAME);
            $schedule->setData(AgentSchedule::schema_fields_DESCRIPTION, '每 30 分钟 tick：轻巡检默认；09:30 全量/15:30 SEO线/20:00 视频线（rotation.json 幂等）');
            $schedule->setData(AgentSchedule::schema_fields_TRIGGER_TYPE, AgentSchedule::TRIGGER_CRON);
            $schedule->setData(AgentSchedule::schema_fields_TRIGGER_EXPR, '*/30 * * * *');
            $schedule->setData(AgentSchedule::schema_fields_PROMPT, $prompt);
            $schedule->setContext([
                'seed' => 'FcdcMotorProjectSeeder',
                'project_id' => $projectId,
                'flow_id' => $flowId,
            ]);
            $schedule->setData(AgentSchedule::schema_fields_STATUS, AgentSchedule::STATUS_ENABLED);
            $schedule->setData(AgentSchedule::schema_fields_NEXT_RUN_AT, $schedule->calculateNextRun());
            $schedule->save();
        } catch (\Throwable $e) {
            if (\defined('STDERR')) {
                fwrite(STDERR, '[FcdcMotorProjectSeeder] schedule failed: ' . $e->getMessage() . "\n");
            }
        }
    }
}
