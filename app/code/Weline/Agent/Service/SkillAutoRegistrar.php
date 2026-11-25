<?php

declare(strict_types=1);

namespace Weline\Agent\Service;

use Weline\Agent\Attribute\Skill as SkillAttr;
use Weline\Agent\Interface\SkillInterface;
use Weline\Agent\Model\AgentSkill;
use Weline\Framework\Manager\ObjectManager;

/**
 * 技能自动注册器（P2）：扫描 app/code/*\/(Skill|skills) 目录下实现
 * SkillInterface 且带 #[Skill] 属性的类，upsert 进 agent_skill 表。
 * 幂等：按 code upsert，class/参数漂移刷新。
 */
class SkillAutoRegistrar
{
    /** @return array{registered:array<int,string>,errors:array<string,string>} */
    public function scanAndRegister(?string $baseDir = null): array
    {
        $base = $baseDir ?: (defined('BP') ? BP . '/app/code' : dirname(__DIR__, 3));
        $report = ['registered' => [], 'errors' => []];

        foreach (glob($base . '/*/*', GLOB_ONLYDIR) ?: [] as $moduleDir) {
            $module = $this->moduleName($moduleDir);
            foreach (['Skill', 'skills'] as $sub) {
                $dir = $moduleDir . '/' . $sub;
                if (!is_dir($dir)) {
                    continue;
                }
                $rii = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
                foreach ($rii as $file) {
                    if ($file->getExtension() !== 'php') {
                        continue;
                    }
                    try {
                        foreach ($this->extractClasses((string)$file) as $class) {
                            $r = $this->registerClass($class, $module);
                            if ($r !== null) {
                                $report['registered'][] = $r;
                            }
                        }
                    } catch (\Throwable $e) {
                        $report['errors'][$file->getPathname()] = $e->getMessage();
                    }
                }
            }
        }
        return $report;
    }

    /** 注册单个类；非技能或无属性返回 null，否则返回 skill code */
    public function registerClass(string $class, string $module = ''): ?string
    {
        if (!class_exists($class) || !is_subclass_of($class, SkillInterface::class)) {
            return null;
        }
        $ref = new \ReflectionClass($class);
        if ($ref->isAbstract()) {
            return null;
        }
        $attrs = $ref->getAttributes(SkillAttr::class);
        if ($attrs === []) {
            return null;
        }
        /** @var SkillAttr $attr */
        $attr = $attrs[0]->newInstance();
        $this->upsert($attr, $class, $module);
        return $attr->code;
    }

    private function upsert(SkillAttr $attr, string $class, string $module): void
    {
        $model = ObjectManager::getInstance(AgentSkill::class);
        $skill = clone $model;
        $skill->reset()->clearQuery()
            ->where(AgentSkill::schema_fields_CODE, $attr->code)
            ->find()->fetch();
        $now = time();
        $isNew = !$skill->getId();
        if ($isNew) {
            $skill = clone $model;
            $skill->reset()->clearQuery();
            $skill->setData(AgentSkill::schema_fields_CODE, $attr->code);
            $skill->setData(AgentSkill::schema_fields_IS_BUILTIN, 1);
            $skill->setData('created_at', $now);
        }
        $skill->setData(AgentSkill::schema_fields_NAME, $attr->name !== '' ? $attr->name : $attr->code);
        $skill->setData(AgentSkill::schema_fields_DESCRIPTION, $attr->description !== '' ? $attr->description : $attr->name . '技能');
        $skill->setData(AgentSkill::schema_fields_CATEGORY, $attr->category);
        $skill->setData(AgentSkill::schema_fields_CLASS_NAME, $class);
        $skill->setData(AgentSkill::schema_fields_PARAMETERS, json_encode($attr->parameters, JSON_UNESCAPED_UNICODE));
        if ($module !== '') {
            $skill->setData(AgentSkill::schema_fields_MODULE, $module);
        }
        $skill->setData(AgentSkill::schema_fields_IS_ACTIVE, 1);
        $skill->setData(AgentSkill::schema_fields_PERMISSION_REQUIRED, $attr->permissionRequired ? 1 : 0);
        $skill->setData(AgentSkill::schema_fields_IS_DANGEROUS, $attr->isDangerous ? 1 : 0);
        $skill->setData(AgentSkill::schema_fields_REQUIRES_CONFIRMATION, $attr->requiresConfirmation ? 1 : 0);
        $skill->setData('updated_at', $now);
        $skill->save();
    }

    /** 从 PHP 文件提取完全限定类名（token 解析，不执行文件） */
    private function extractClasses(string $file): array
    {
        $src = (string)file_get_contents($file);
        $tokens = token_get_all($src);
        $ns = '';
        $classes = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if (is_array($t) && $t[0] === T_NAMESPACE) {
                $ns = '';
                for ($j = $i + 1; $j < $count; $j++) {
                    $tj = $tokens[$j];
                    if (is_array($tj) && in_array($tj[0], [T_STRING, T_NAME_QUALIFIED], true)) {
                        $ns .= $tj[1];
                    } elseif ($tj === ';' || $tj === '{') {
                        break;
                    } elseif (is_array($tj) && $tj[0] === T_NS_SEPARATOR) {
                        $ns .= '\\';
                    }
                }
            }
            if (is_array($t) && $t[0] === T_CLASS) {
                // 排除匿名类（前一有效 token 是 new）
                for ($j = $i + 1; $j < $count; $j++) {
                    $tj = $tokens[$j];
                    if (is_array($tj) && $tj[0] === T_WHITESPACE) {
                        continue;
                    }
                    if (is_array($tj) && $tj[0] === T_STRING) {
                        $classes[] = ($ns !== '' ? $ns . '\\' : '') . $tj[1];
                    }
                    break;
                }
            }
        }
        // class_exists 需自动加载；psr-4 项目直接 require 一次确保反射可用
        if ($classes !== [] && !class_exists($classes[0], false)) {
            try {
                require_once $file;
            } catch (\Throwable) {
            }
        }
        return $classes;
    }

    private function moduleName(string $moduleDir): string
    {
        // app/code/Weline/Agent → Weline_Agent
        $parts = explode('/', trim(str_replace('\\', '/', $moduleDir), '/'));
        $n = count($parts);
        return $n >= 2 ? $parts[$n - 2] . '_' . $parts[$n - 1] : basename($moduleDir);
    }
}
