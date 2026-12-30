<?php

declare(strict_types=1);

namespace Weline\MroParts\Service;

/**
 * 密封件工程截面/形态示意图 SVG 生成器（纯静态、无外部依赖）。
 *
 * 只画密封类型的标准工程结构示意并标注 ID/OD/CS 等符号尺寸，
 * 不画虚构的实测毫米数、不冒充 OEM 原厂图纸或实拍照片。
 */
final class SealSchematicSvg
{
    public static function fileBaseForOem(string $oem): string
    {
        return trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($oem))), '-');
    }

    public static function normalizeKind(string $partKind, string $name = ''): string
    {
        $k = strtolower(trim($partKind));
        $map = [
            'o_ring' => 'o_ring',
            'oring' => 'o_ring',
            'o-ring' => 'o_ring',
            'oil_seal' => 'oil_seal',
            'lip_seal' => 'oil_seal',
            'backup_ring' => 'backup_ring',
            'back_up_ring' => 'backup_ring',
            'piston_ring' => 'piston_ring',
            'square_ring' => 'piston_ring',
            'packing' => 'packing',
            'foam_gasket' => 'foam_gasket',
            'gasket' => 'gasket',
            'gasket_set' => 'gasket_set',
            'gasket_kit' => 'gasket_kit',
            'seal_kit' => 'seal_kit',
            'kit' => 'seal_kit',
            'custom_service' => 'custom_service',
        ];
        if (isset($map[$k])) {
            return $map[$k];
        }

        $n = strtolower($name);
        return match (true) {
            str_contains($n, 'foam') && str_contains($n, 'gasket') => 'foam_gasket',
            str_contains($n, 'o-ring') || str_contains($n, 'o ring') => ($k !== 'seal_kit' ? 'o_ring' : 'seal_kit'),
            str_contains($n, 'oil seal') || str_contains($n, 'lip seal') || str_contains($n, 'shaft seal') => 'oil_seal',
            str_contains($n, 'back-up') || str_contains($n, 'backup') => 'backup_ring',
            str_contains($n, 'packing') => 'packing',
            str_contains($n, 'gasket set') => 'gasket_set',
            str_contains($n, 'gasket') => 'gasket',
            str_contains($n, 'kit') => 'seal_kit',
            default => 'o_ring',
        };
    }

    public static function kindLabel(string $partKind, string $name = ''): string
    {
        return match (self::normalizeKind($partKind, $name)) {
            'o_ring' => 'O-Ring',
            'oil_seal' => 'Shaft Lip Seal',
            'backup_ring' => 'Backup Ring',
            'piston_ring' => 'Piston Seal Ring',
            'packing' => 'Packing Seal',
            'foam_gasket' => 'Foam Housing Gasket',
            'gasket' => 'Flat Gasket',
            'gasket_set' => 'Gasket Set',
            'gasket_kit' => 'Gasket & O-Ring Kit',
            'seal_kit' => 'Seal Kit',
            'custom_service' => 'Custom Seal Sourcing',
            default => 'Seal',
        };
    }

    public static function render(string $partKind, string $name = ''): string
    {
        $kind = self::normalizeKind($partKind, $name);
        $label = self::kindLabel($kind, $name);
        $body = match ($kind) {
            'oil_seal' => self::oilSealBody(),
            'foam_gasket', 'gasket' => self::gasketBody($kind === 'foam_gasket'),
            'gasket_set' => self::gasketSetBody(),
            'seal_kit', 'gasket_kit', 'custom_service' => self::kitBody($kind === 'custom_service'),
            'backup_ring' => self::annulusWithSection('backup_ring'),
            'packing', 'piston_ring' => self::annulusWithSection('piston_ring'),
            default => self::annulusWithSection('o_ring'),
        };

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 360 360" width="360" height="360" role="img" aria-label="'
            . self::e($label . ' schematic') . '">'
            . '<defs>'
            . '<pattern id="grid" width="18" height="18" patternUnits="userSpaceOnUse">'
            . '<path d="M18 0H0V18" fill="none" stroke="#e2e8f0" stroke-width="0.8"/></pattern>'
            . '<pattern id="rubberHatch" width="7" height="7" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">'
            . '<rect width="7" height="7" fill="#fef3c7"/><line x1="0" y1="0" x2="0" y2="7" stroke="#d97706" stroke-width="2"/></pattern>'
            . '<pattern id="metalHatch" width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(-45)">'
            . '<rect width="6" height="6" fill="#e2e8f0"/><line x1="0" y1="0" x2="0" y2="6" stroke="#64748b" stroke-width="1.3"/></pattern>'
            . '<marker id="dimArr" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse">'
            . '<path d="M0 1L9 5L0 9" fill="none" stroke="#475569" stroke-width="1.6"/></marker>'
            . '</defs>'
            . '<rect x="1" y="1" width="358" height="358" rx="14" fill="#f8fafc" stroke="#cbd5e1" stroke-width="2"/>'
            . '<rect x="2" y="2" width="356" height="320" rx="13" fill="url(#grid)"/>'
            . '<rect x="14" y="14" width="112" height="24" rx="12" fill="#122844"/>'
            . '<text x="70" y="30" text-anchor="middle" font-family="Arial, Helvetica, sans-serif" font-size="11" font-weight="700" fill="#fbbf24" letter-spacing="0.8">SECTION PROFILE</text>'
            . $body
            . '<rect x="2" y="318" width="356" height="40" fill="#ffffff"/>'
            . '<line x1="2" y1="318" x2="358" y2="318" stroke="#cbd5e1" stroke-width="1.5"/>'
            . '<text x="180" y="335" text-anchor="middle" font-family="Arial, Helvetica, sans-serif" font-size="14" font-weight="700" fill="#122844">' . self::e($label) . '</text>'
            . '<text x="180" y="350" text-anchor="middle" font-family="Arial, Helvetica, sans-serif" font-size="9.5" fill="#64748b">Type schematic · Not to scale · Match by OEM part no.</text>'
            . '</svg>';
    }

    private static function annulusWithSection(string $variant): string
    {
        $bandFill = $variant === 'backup_ring' ? '#f5f2e8' : '#fef3c7';
        $ringStroke = $variant === 'o_ring' ? '#d97706' : '#122844';
        $scarf = '';
        if ($variant === 'backup_ring') {
            // 开口挡圈 45° 斜切口
            $scarf = '<line x1="232" y1="68" x2="202" y2="122" stroke="#f8fafc" stroke-width="9"/>'
                . '<line x1="232" y1="68" x2="202" y2="122" stroke="#122844" stroke-width="2.5"/>';
        }
        $ring = '<path d="M180 56 A96 96 0 1 0 180 248 A96 96 0 1 0 180 56 Z '
            . 'M180 104 A48 48 0 1 1 180 200 A48 48 0 1 1 180 104 Z" fill="' . $bandFill . '" fill-rule="evenodd" stroke="' . $ringStroke . '" stroke-width="3"/>'
            . '<circle cx="180" cy="152" r="96" fill="none" stroke="#122844" stroke-width="2.5"/>'
            . '<circle cx="180" cy="152" r="48" fill="none" stroke="#122844" stroke-width="2.5"/>'
            . '<line x1="62" y1="152" x2="298" y2="152" stroke="#64748b" stroke-width="1.3" stroke-dasharray="8 4 2 4"/>'
            . '<line x1="180" y1="40" x2="180" y2="264" stroke="#64748b" stroke-width="1.3" stroke-dasharray="8 4 2 4"/>'
            . $scarf
            // OD 尺寸箭头
            . '<line x1="84" y1="272" x2="276" y2="272" stroke="#475569" stroke-width="1.5" marker-start="url(#dimArr)" marker-end="url(#dimArr)"/>'
            . '<line x1="84" y1="248" x2="84" y2="280" stroke="#94a3b8" stroke-width="1.2"/>'
            . '<line x1="276" y1="248" x2="276" y2="280" stroke="#94a3b8" stroke-width="1.2"/>'
            . '<rect x="166" y="262" width="28" height="18" rx="3" fill="#f8fafc"/>'
            . '<text x="180" y="275" text-anchor="middle" font-family="Arial, sans-serif" font-size="12" font-weight="700" fill="#122844">OD</text>';

        // 剖面细节气泡
        if ($variant === 'o_ring') {
            $section = '<circle cx="300" cy="242" r="26" fill="url(#rubberHatch)" stroke="#122844" stroke-width="2.5"/>'
                . '<line x1="300" y1="210" x2="300" y2="274" stroke="#64748b" stroke-width="1.1" stroke-dasharray="4 3"/>'
                . '<text x="300" y="283" text-anchor="middle" font-family="Arial, sans-serif" font-size="10" font-weight="700" fill="#475569">CS</text>';
        } elseif ($variant === 'backup_ring') {
            $section = '<rect x="266" y="232" width="68" height="18" rx="2" fill="#f5f2e8" stroke="#122844" stroke-width="2.5"/>'
                . '<line x1="282" y1="228" x2="282" y2="254" stroke="#64748b" stroke-width="1.2"/>'
                . '<text x="300" y="270" text-anchor="middle" font-family="Arial, sans-serif" font-size="10" font-weight="700" fill="#475569">THK</text>';
        } else {
            $section = '<rect x="278" y="218" width="44" height="44" fill="url(#rubberHatch)" stroke="#122844" stroke-width="2.5"/>'
                . '<text x="300" y="276" text-anchor="middle" font-family="Arial, sans-serif" font-size="10" font-weight="700" fill="#475569">SQ CS</text>';
        }

        // ID 指引线标注
        $idNote = '<line x1="180" y1="152" x2="120" y2="92" stroke="#475569" stroke-width="1.3"/>'
            . '<circle cx="180" cy="152" r="2.5" fill="#475569"/>'
            . '<rect x="76" y="74" width="44" height="20" rx="4" fill="#ffffff" stroke="#cbd5e1"/>'
            . '<text x="98" y="88" text-anchor="middle" font-family="Arial, sans-serif" font-size="11" font-weight="700" fill="#122844">ID</text>';

        return $ring . $idNote . $section;
    }

    private static function oilSealBody(): string
    {
        // 旋转轴唇口油封对称半剖面：金属外骨架 + 橡胶体 + 斜唇 + 箍紧弹簧 + 中心轴
        $half = static function (bool $left): string {
            if ($left) {
                return '<rect x="58" y="76" width="24" height="180" fill="url(#metalHatch)" stroke="#122844" stroke-width="2.4"/>'
                    . '<path d="M82 76 L114 76 L114 236 L96 236 L96 150 L118 186 L82 190 Z" fill="url(#rubberHatch)" stroke="#122844" stroke-width="2.3" stroke-linejoin="round"/>'
                    . '<circle cx="111" cy="183" r="7.5" fill="#fef3c7" stroke="#122844" stroke-width="2"/>'
                    . '<circle cx="111" cy="183" r="3" fill="none" stroke="#122844" stroke-width="1.3"/>';
            }
            return '<rect x="278" y="76" width="24" height="180" fill="url(#metalHatch)" stroke="#122844" stroke-width="2.4"/>'
                . '<path d="M278 76 L246 76 L246 236 L264 236 L264 150 L242 186 L278 190 Z" fill="url(#rubberHatch)" stroke="#122844" stroke-width="2.3" stroke-linejoin="round"/>'
                . '<circle cx="249" cy="183" r="7.5" fill="#fef3c7" stroke="#122844" stroke-width="2"/>'
                . '<circle cx="249" cy="183" r="3" fill="none" stroke="#122844" stroke-width="1.3"/>';
        };

        return $half(true) . $half(false)
            // 轴
            . '<rect x="120" y="60" width="120" height="214" fill="#e2e8f0" stroke="#122844" stroke-width="2"/>'
            . '<line x1="120" y1="64" x2="240" y2="64" stroke="#64748b" stroke-width="1.5"/>'
            . '<line x1="180" y1="48" x2="180" y2="286" stroke="#64748b" stroke-width="1.3" stroke-dasharray="9 4 2 4"/>'
            // 防尘唇（外侧小唇）
            . '<path d="M96 108 L118 102 L118 110 L96 118 Z" fill="url(#rubberHatch)" stroke="#122844" stroke-width="1.8"/>'
            . '<path d="M264 108 L242 102 L242 110 L264 118 Z" fill="url(#rubberHatch)" stroke="#122844" stroke-width="1.8"/>'
            // OD 标注
            . '<line x1="36" y1="76" x2="36" y2="256" stroke="#475569" stroke-width="1.5" marker-start="url(#dimArr)" marker-end="url(#dimArr)"/>'
            . '<text x="28" y="170" text-anchor="middle" transform="rotate(-90 28 170)" font-family="Arial, sans-serif" font-size="11" font-weight="700" fill="#122844">OD</text>'
            // 密封唇接触带强调
            . '<circle cx="120" cy="186" r="4" fill="#d97706"/>'
            . '<circle cx="240" cy="186" r="4" fill="#d97706"/>'
            . '<line x1="120" y1="186" x2="74" y2="284" stroke="#475569" stroke-width="1.3"/>'
            . '<rect x="28" y="280" width="96" height="20" rx="4" fill="#fffbeb" stroke="#f59e0b"/>'
            . '<text x="76" y="294" text-anchor="middle" font-family="Arial, sans-serif" font-size="10.5" font-weight="700" fill="#92400e">Sealing lip</text>'
            // 弹簧标注
            . '<line x1="249" y1="183" x2="294" y2="64" stroke="#475569" stroke-width="1.3"/>'
            . '<rect x="256" y="44" width="80" height="20" rx="4" fill="#ffffff" stroke="#cbd5e1"/>'
            . '<text x="296" y="58" text-anchor="middle" font-family="Arial, sans-serif" font-size="10.5" font-weight="700" fill="#122844">Garter spring</text>';
    }

    private static function gasketBody(bool $foam): string
    {
        $fill = $foam ? '#334155' : '#e7d2ab';
        $holeFill = '#f8fafc';
        $holes = '';
        foreach ([[102, 96], [258, 96], [102, 236], [258, 236]] as [$cx, $cy]) {
            $holes .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="13" fill="' . $holeFill . '" stroke="#122844" stroke-width="2.2"/>'
                . '<circle cx="' . $cx . '" cy="' . $cy . '" r="19" fill="none" stroke="#94a3b8" stroke-width="1" stroke-dasharray="3 3"/>';
        }
        return '<rect x="66" y="72" width="228" height="188" rx="34" fill="' . $fill . '" stroke="#122844" stroke-width="2.6"/>'
            . '<rect x="122" y="118" width="116" height="96" rx="30" fill="' . $holeFill . '" stroke="#122844" stroke-width="2.5"/>'
            . $holes
            . '<line x1="46" y1="166" x2="314" y2="166" stroke="#64748b" stroke-width="1.2" stroke-dasharray="8 4 2 4"/>'
            . '<line x1="180" y1="52" x2="180" y2="280" stroke="#64748b" stroke-width="1.2" stroke-dasharray="8 4 2 4"/>'
            . '<line x1="66" y1="284" x2="294" y2="284" stroke="#475569" stroke-width="1.4" marker-start="url(#dimArr)" marker-end="url(#dimArr)"/>'
            . '<text x="180" y="303" text-anchor="middle" font-family="Arial, sans-serif" font-size="11" font-weight="700" fill="#122844">W (bolt span)</text>'
            . '<line x1="316" y1="72" x2="316" y2="260" stroke="#475569" stroke-width="1.4" marker-start="url(#dimArr)" marker-end="url(#dimArr)"/>'
            . '<text x="326" y="170" text-anchor="middle" transform="rotate(-90 326 170)" font-family="Arial, sans-serif" font-size="11" font-weight="700" fill="#122844">H</text>';
    }

    private static function gasketSetBody(): string
    {
        // 平面主垫片 + 两张小垫片与 O 圈平铺
        return '<rect x="52" y="80" width="150" height="122" rx="22" fill="#e7d2ab" stroke="#122844" stroke-width="2.4"/>'
            . '<circle cx="127" cy="141" r="32" fill="#f8fafc" stroke="#122844" stroke-width="2"/>'
            . '<circle cx="74" cy="102" r="8" fill="#f8fafc" stroke="#122844" stroke-width="2"/>'
            . '<circle cx="180" cy="102" r="8" fill="#f8fafc" stroke="#122844" stroke-width="2"/>'
            . '<circle cx="74" cy="180" r="8" fill="#f8fafc" stroke="#122844" stroke-width="2"/>'
            . '<circle cx="180" cy="180" r="8" fill="#f8fafc" stroke="#122844" stroke-width="2"/>'
            . '<rect x="66" y="214" width="126" height="86" rx="16" fill="#d9be8f" stroke="#122844" stroke-width="2.2"/>'
            . '<rect x="102" y="234" width="54" height="46" rx="10" fill="#f8fafc" stroke="#122844" stroke-width="2"/>'
            . '<circle cx="244" cy="226" r="34" fill="none" stroke="#1f2937" stroke-width="12"/>'
            . '<circle cx="244" cy="226" r="40" fill="none" stroke="#122844" stroke-width="1.5"/>'
            . '<circle cx="244" cy="226" r="28" fill="none" stroke="#122844" stroke-width="1.5"/>'
            . '<circle cx="272" cy="142" r="44" fill="none" stroke="#1f2937" stroke-width="15"/>'
            . '<circle cx="272" cy="142" r="51.5" fill="none" stroke="#122844" stroke-width="1.5"/>'
            . '<circle cx="272" cy="142" r="36.5" fill="none" stroke="#122844" stroke-width="1.5"/>';
    }

    private static function kitBody(bool $custom): string
    {
        // 组合包平铺：中央唇口油封环（金属外圈 + 橡胶唇）、PTFE 挡圈、3 个橡胶 O 圈
        $accent = $custom ? '<circle cx="180" cy="52" r="14" fill="#f59e0b"/><text x="180" y="58" text-anchor="middle" font-family="Arial, sans-serif" font-size="17" font-weight="800" fill="#122844">+</text>' : '';
        return $accent
            // 主油封/主密封环（左上偏中）
            . '<circle cx="138" cy="146" r="60" fill="#cbd5e1" stroke="#122844" stroke-width="2.5"/>'
            . '<circle cx="138" cy="146" r="50" fill="#1f2937" stroke="#122844" stroke-width="2"/>'
            . '<circle cx="138" cy="146" r="32" fill="#f8fafc" stroke="#122844" stroke-width="2.5"/>'
            . '<circle cx="138" cy="146" r="44" fill="none" stroke="#475569" stroke-width="1.2"/>'
            // PTFE 象牙白挡圈（右侧）
            . '<path d="M272 96 A44 44 0 1 0 272 184 A44 44 0 1 0 272 96 Z M272 120 A20 20 0 1 1 272 160 A20 20 0 1 1 272 120 Z" fill="#f5f2e8" fill-rule="evenodd" stroke="#122844" stroke-width="2.4"/>'
            . '<line x1="296" y1="100" x2="282" y2="126" stroke="#122844" stroke-width="2"/>'
            // 两个橡胶 O 圈
            . '<circle cx="232" cy="238" r="30" fill="none" stroke="#1f2937" stroke-width="11"/>'
            . '<circle cx="232" cy="238" r="35.5" fill="none" stroke="#0f172a" stroke-width="1.2"/>'
            . '<circle cx="232" cy="238" r="24.5" fill="none" stroke="#0f172a" stroke-width="1.2"/>'
            . '<circle cx="104" cy="250" r="20" fill="none" stroke="#1f2937" stroke-width="8"/>'
            . '<circle cx="104" cy="250" r="24" fill="none" stroke="#0f172a" stroke-width="1.2"/>'
            . '<circle cx="104" cy="250" r="16" fill="none" stroke="#0f172a" stroke-width="1.2"/>'
            // 小纤维垫片
            . '<rect x="152" y="232" width="40" height="38" rx="8" fill="#d9be8f" stroke="#122844" stroke-width="2"/>'
            . '<circle cx="172" cy="251" r="10" fill="#f8fafc" stroke="#122844" stroke-width="2"/>'
            // 引线标注
            . '<line x1="138" y1="146" x2="62" y2="56" stroke="#475569" stroke-width="1.2"/>'
            . '<text x="30" y="52" font-family="Arial, sans-serif" font-size="10.5" font-weight="700" fill="#122844">Lip seal</text>'
            . '<line x1="282" y1="130" x2="322" y2="72" stroke="#475569" stroke-width="1.2"/>'
            . '<text x="278" y="62" font-family="Arial, sans-serif" font-size="10.5" font-weight="700" fill="#122844">Back-up</text>'
            . '<line x1="232" y1="238" x2="294" y2="286" stroke="#475569" stroke-width="1.2"/>'
            . '<text x="290" y="302" text-anchor="middle" font-family="Arial, sans-serif" font-size="10.5" font-weight="700" fill="#122844">O-rings</text>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
