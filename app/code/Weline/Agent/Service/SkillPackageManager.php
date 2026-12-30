<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Model\AgentRole;
use Weline\Agent\Model\AgentSkill;
use Weline\Framework\Manager\ObjectManager;

class SkillPackageManager
{
    public function __construct(
        private readonly AgentSkill $skillModel,
    ) {}

    public function getSkill(string $code): ?AgentSkill
    {
        $skill = $this->skillModel->reset()
            ->where(AgentSkill::schema_fields_CODE, $code)
            ->where(AgentSkill::schema_fields_IS_ACTIVE, 1)
            ->find()
            ->fetch();

        return $skill->getId() ? $skill : null;
    }

    public function getAllSkills(): array
    {
        $skills = $this->skillModel->reset()
            ->where(AgentSkill::schema_fields_IS_ACTIVE, 1)
            ->select()
            ->fetch();

        // 返回给调用方，且下游会调用 getParameters() 等模型方法，保留对象。
        return $skills->toModels();
    }

    /**
     * @param list<string> $extraSkillCodes 额外技能码（如插件贡献），与角色技能取并集
     */
    public function getSkillsForRole(AgentRole $role, array $extraSkillCodes = []): array
    {
        $skillCodes = array_values(array_unique(array_merge(
            $role->getSkills(),
            $extraSkillCodes
        )));
        if (empty($skillCodes)) {
            return [];
        }

        $skills = $this->skillModel->reset()
            ->where(AgentSkill::schema_fields_CODE, $skillCodes, 'IN')
            ->where(AgentSkill::schema_fields_IS_ACTIVE, 1)
            ->select()
            ->fetch();

        // getToolsForRole() 会调用 getParameters()，保留对象。
        return $skills->toModels();
    }

    public function getToolsForRole(AgentRole $role, array $extraSkillCodes = []): array
    {
        return $this->toolsFromSkills($this->getSkillsForRole($role, $extraSkillCodes));
    }

    /**
     * 仅按技能码解析工具表（流程节点 skill_codes 覆盖角色清单时用）。
     *
     * @param list<string> $skillCodes
     * @return list<array{name:string,description:string,parameters:array}>
     */
    public function getToolsForCodes(array $skillCodes): array
    {
        $codes = array_values(array_unique(array_filter(array_map(
            static fn($c) => strtolower(trim((string)$c)),
            $skillCodes
        ))));
        if ($codes === []) {
            return [];
        }

        $skills = $this->skillModel->reset()
            ->where(AgentSkill::schema_fields_CODE, $codes, 'IN')
            ->where(AgentSkill::schema_fields_IS_ACTIVE, 1)
            ->select()
            ->fetch();

        return $this->toolsFromSkills($skills->toModels());
    }

    /**
     * @param list<AgentSkill> $skills
     * @return list<array{name:string,description:string,parameters:array}>
     */
    private function toolsFromSkills(array $skills): array
    {
        $tools = [];
        foreach ($skills as $skill) {
            // schema 单一事实源是技能类：DB parameters/description 只是注册快照，
            // 类迭代后快照漂移会让模型永远看不见新动作（org.route 实测漂移过两轮）。
            // class_name 可解析时以类为准，无类技能（API 包安装型）回落 DB 快照。
            $parameters = $this->resolveEffectiveParameters($skill);
            if (!is_array($parameters) || empty($parameters)) {
                $parameters = [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                ];
            }

            $tools[] = [
                'name' => (string)$skill->getData(AgentSkill::schema_fields_CODE),
                'description' => $this->resolveEffectiveDescription($skill),
                'parameters' => $parameters,
            ];
        }

        return $tools;
    }

    /**
     * 有效 schema 公开读取（BUG-305，2026-12-03）：后台技能详情页展示用——
     * DB 种子参数是安装时化石快照（实测 23 启用技能 21 漂移），详情页直渲
     * 化石会让运营按不存在的参数/能力配置角色。运行时口径与 getToolsForRole
     * 完全一致：类 getParametersForCode/getParameters 优先，回落 DB 快照。
     */
    public function effectiveParameters(AgentSkill $skill): array
    {
        return $this->resolveEffectiveParameters($skill);
    }

    /** 有效描述公开读取（同 BUG-305）：类优先回落 DB */
    public function effectiveDescription(AgentSkill $skill): string
    {
        return $this->resolveEffectiveDescription($skill);
    }

    /** 类优先解析有效 schema；无类/类异常回落 DB 快照 */
    private function resolveEffectiveParameters(AgentSkill $skill): array
    {
        $instance = $this->resolveSkillInstance($skill);
        if ($instance instanceof SkillInterface) {
            try {
                // per-code schema 收窄（BUG-147，2026-11-30）：一类多码技能
                // （todo.read/write 同 TodoSkill、filesystem.* 同 FilesystemSkill）
                // 类级 getParameters 是全部子码的超集——read 码暴露写参数、
                // write 码暴露 action 枚举，每回合每次迭代的 wire 都白烧。
                // 类可选实现 getParametersForCode($code) 按码收窄（duck-typing，
                // 不进接口——第三方技能零负担）；执行层本就按参数形态分流，
                // 收窄只影响模型 wire 不影响执行。
                $code = (string)$skill->getData(AgentSkill::schema_fields_CODE);
                if ($code !== '' && method_exists($instance, 'getParametersForCode')) {
                    $variant = $instance->getParametersForCode($code);
                    if (is_array($variant) && $variant !== []) {
                        return $variant;
                    }
                }
                $params = $instance->getParameters();
                if (is_array($params) && $params !== []) {
                    return $params;
                }
            } catch (\Throwable) {
            }
        }
        return $skill->getParameters();
    }

    /** 类优先解析有效描述；无类/空描述回落 DB 快照 */
    private function resolveEffectiveDescription(AgentSkill $skill): string
    {
        $instance = $this->resolveSkillInstance($skill);
        if ($instance instanceof SkillInterface) {
            try {
                $desc = trim((string)$instance->getDescription());
                if ($desc !== '') {
                    return $desc;
                }
            } catch (\Throwable) {
            }
        }
        return (string)($skill->getData(AgentSkill::schema_fields_DESCRIPTION) ?? '');
    }

    /** class_name → 技能实例（不可解析返回 null）；按类名静态缓存避免回合内重复构造 */
    private function resolveSkillInstance(AgentSkill $skill): ?SkillInterface
    {
        static $pool = [];
        $class = trim((string)$skill->getData(AgentSkill::schema_fields_CLASS_NAME));
        if ($class === '' || !class_exists($class)) {
            return null;
        }
        if (array_key_exists($class, $pool)) {
            return $pool[$class];
        }
        $instance = null;
        try {
            $candidate = ObjectManager::getInstance($class);
            if ($candidate instanceof SkillInterface) {
                $instance = $candidate;
            }
        } catch (\Throwable) {
        }
        $pool[$class] = $instance;
        return $instance;
    }

    public function install(array $skillData): AgentSkill
    {
        $skill = $this->skillModel;
        $skill->setData(AgentSkill::schema_fields_CODE, $skillData['code']);
        $skill->setData(AgentSkill::schema_fields_NAME, $skillData['name']);
        $skill->setData(AgentSkill::schema_fields_DESCRIPTION, $skillData['description'] ?? '');
        $skill->setData(AgentSkill::schema_fields_CATEGORY, $skillData['category'] ?? 'api');

        if (isset($skillData['class_name'])) {
            $skill->setData(AgentSkill::schema_fields_CLASS_NAME, $skillData['class_name']);
        }
        if (isset($skillData['parameters'])) {
            $skill->setParameters($skillData['parameters']);
        }
        if (isset($skillData['permission_required'])) {
            $skill->setPermissionRequired($skillData['permission_required']);
        }
        if (isset($skillData['is_dangerous'])) {
            $skill->setData(AgentSkill::schema_fields_IS_DANGEROUS, $skillData['is_dangerous'] ? 1 : 0);
        }
        if (isset($skillData['requires_confirmation'])) {
            $skill->setData(AgentSkill::schema_fields_REQUIRES_CONFIRMATION, $skillData['requires_confirmation'] ? 1 : 0);
        }

        $skill->save();
        return $skill;
    }

    public function uninstall(string $code): bool
    {
        $skill = $this->getSkill($code);
        if (!$skill) {
            return false;
        }

        if ($skill->getData(AgentSkill::schema_fields_IS_BUILTIN)) {
            return false;
        }

        $skill->delete();
        return true;
    }

    public function disable(string $code): bool
    {
        $skill = $this->getSkill($code);
        if (!$skill) {
            return false;
        }

        $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 0);
        $skill->save();
        return true;
    }

    public function enable(string $code): bool
    {
        $skill = $this->skillModel->reset()
            ->where(AgentSkill::schema_fields_CODE, $code)
            ->find()
            ->fetch();

        if (!$skill->getId()) {
            return false;
        }

        $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 1);
        $skill->save();
        return true;
    }

    public function getSkillsByCategory(string $category): array
    {
        $skills = $this->skillModel->reset()
            ->where(AgentSkill::schema_fields_CATEGORY, $category)
            ->where(AgentSkill::schema_fields_IS_ACTIVE, 1)
            ->select()
            ->fetch();

        // 与 getAllSkills() 同口径：返回对象供下游调用模型方法。
        return $skills->toModels();
    }
}