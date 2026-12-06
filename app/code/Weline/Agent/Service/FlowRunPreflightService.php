<?php
declare(strict_types=1);

namespace Weline\Agent\Service;

/**
 * 流程启动预检（REQ-启动智能化）
 *
 * 判定一次启动是否「信息就绪」：
 *  - 流程中没有任何 requires_input 节点 → ready（输入可为空，走默认输入）
 *  - 有需要输入的节点且调用方没给到有效输入 → ask：
 *    返回逐节点询问清单 + 拟人化 question，由前端表单/智能体向用户收集
 *  - 输入有效 → ready
 *
 * 「有效输入」判定：非空且不是纯启动口令（开始/启动/run 等）——
 * 用户对智能体说「开始」时没有任何业务信息，必须触发询问。
 *
 * 调用方：Api/V1/Flow::postRunPreflight（画布按钮链路）、FlowRunSkill（chat 链路）。
 */
class FlowRunPreflightService
{
    /** 无任何输入需求时的兜底输入（与前端 quickRun 口径一致） */
    public const DEFAULT_INPUT = '按流程既定目标执行';

    /** 纯启动口令：这类输入不携带业务信息，视同未输入 */
    private const TRIVIAL_INPUTS = [
        '开始', '开始吧', '开始了', '启动', '启动吧', '运行', '运行吧', '跑', '跑吧', '跑起来',
        '执行', '执行吧', '干活', '开工', '可以开始了', '开始执行', '开始运行',
        'go', 'start', 'run', 'ok', 'okay', 'yes', '好', '好的', '嗯', '嗯嗯', '行',
    ];

    /**
     * @param array $flow FlowCanvasService::loadFlow 返回结构（含 graph.nodes）
     * @return array{verdict:string, effective_input:string, nodes:list<array>, question:string, flow_status:string}
     */
    public function evaluate(array $flow, string $inputText): array
    {
        $inputText = trim($inputText);
        $status = (string)($flow['status'] ?? '');
        $needNodes = [];
        foreach ((array)($flow['graph']['nodes'] ?? []) as $n) {
            if (!is_array($n) || empty($n['requires_input'])) {
                continue;
            }
            $key = trim((string)($n['node_key'] ?? ''));
            $label = trim((string)($n['label'] ?? ''));
            $needNodes[] = [
                'node_key' => $key,
                'label' => $label !== '' ? $label : $key,
                'input_prompt' => trim((string)($n['input_prompt'] ?? '')),
            ];
        }

        // 无输入需求节点：直接就绪（输入为空走默认；非空透传）
        if ($needNodes === []) {
            return [
                'verdict' => 'ready',
                'effective_input' => $inputText !== '' ? $inputText : self::DEFAULT_INPUT,
                'nodes' => [],
                'question' => '',
                'flow_status' => $status,
            ];
        }

        // 有需求节点：有效输入则就绪（用户已经把信息说清了）
        if ($inputText !== '' && !$this->isTrivialInput($inputText)) {
            return [
                'verdict' => 'ready',
                'effective_input' => $inputText,
                'nodes' => $needNodes,
                'question' => '',
                'flow_status' => $status,
            ];
        }

        return [
            'verdict' => 'ask',
            'effective_input' => '',
            'nodes' => $needNodes,
            'question' => $this->buildQuestion((string)($flow['name'] ?? ''), $needNodes),
            'flow_status' => $status,
        ];
    }

    /** 纯启动口令判定（去标点/空白/大小写后精确命中；长度 ≤12 的泛启动短语也算） */
    public function isTrivialInput(string $input): bool
    {
        $s = trim($input);
        if ($s === '') {
            return true;
        }
        // 去标点与空白，统一小写
        $stripped = mb_strtolower((string)preg_replace('/[\s\p{P}\p{S}]+/u', '', $s));
        if ($stripped === '') {
            return true;
        }
        foreach (self::TRIVIAL_INPUTS as $t) {
            if ($stripped === mb_strtolower((string)preg_replace('/[\s\p{P}\p{S}]+/u', '', $t))) {
                return true;
            }
        }
        // 超短输入（≤4 字符）不可能携带业务信息
        if (mb_strlen($stripped) <= 2) {
            return true;
        }
        return false;
    }

    /**
     * 缺参时的拟人化询问文本（agent 可直接转述；前端表单以此为标题）
     * @param list<array{node_key:string,label:string,input_prompt:string}> $needNodes
     */
    public function buildQuestion(string $flowName, array $needNodes): string
    {
        $name = trim($flowName) !== '' ? '「' . trim($flowName) . '」' : '这个流程';
        $lines = ['启动' . $name . '之前，还需要你提供一些信息：'];
        $i = 0;
        foreach ($needNodes as $n) {
            $i++;
            $prompt = trim((string)($n['input_prompt'] ?? ''));
            $ask = $prompt !== '' ? $prompt : '该节点执行所需的业务信息（对象、范围、要求等）';
            $lines[] = $i . '. 节点「' . $n['label'] . '」——' . $ask;
        }
        $lines[] = '请把答案发给我（逐项或一段自由描述都行），信息齐全后我会立即启动流程；'
            . '如果你确认不需要补充，也可以说「直接运行」，我将按流程既定目标执行。';
        return implode("\n", $lines);
    }

    /**
     * 把用户答案合并为最终运行输入：
     * 原始输入非口令时保留在前；逐节点答案按节点分节附后（机器友好，下游节点可定位自己的段落）
     *
     * @param string $baseInput 用户最初输入（可为空/口令）
     * @param list<array{node_key:string,label:string,input_prompt:string}> $needNodes
     * @param array<string,string> $answers node_key => 答案（前端表单）或 ['_free'=>自由文本]
     */
    public function mergeInput(string $baseInput, array $needNodes, array $answers): string
    {
        $base = trim($baseInput);
        if ($base !== '' && $this->isTrivialInput($base)) {
            $base = '';
        }
        $sections = [];
        $free = trim((string)($answers['_free'] ?? ''));
        foreach ($needNodes as $n) {
            $a = trim((string)($answers[$n['node_key']] ?? ''));
            if ($a === '') {
                continue;
            }
            $sections[] = '【节点「' . $n['label'] . '」所需信息】' . $a;
        }
        $parts = [];
        if ($base !== '') {
            $parts[] = $base;
        }
        if ($sections !== []) {
            $parts[] = implode("\n", $sections);
        }
        if ($free !== '') {
            $parts[] = $free;
        }
        $merged = trim(implode("\n\n", $parts));
        return $merged !== '' ? $merged : self::DEFAULT_INPUT;
    }
}
