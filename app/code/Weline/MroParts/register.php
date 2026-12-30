<?php

declare(strict_types=1);

use Weline\Framework\Register\Register;

Register::register(
    Register::MODULE,
    'Weline_MroParts',
    __DIR__,
    '1.0.0',
    'MRO 设备专用零件与密封件模块：mro_part 产品类型、OEM 件号与交叉参考、设备容器与爆炸图定位、批量/定制 RFQ',
    ['Weline_Framework', 'Weline_Websites', 'Weline_Product', 'Weline_Seo', 'Weline_Theme', 'Weline_ModuleRouter'],
);
