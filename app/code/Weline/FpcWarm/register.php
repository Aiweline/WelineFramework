<?php

declare(strict_types=1);

use Weline\Framework\Register\Register;

Register::register(
    Register::MODULE,
    'Weline_FpcWarm',
    __DIR__,
    '1.0.28',
    'FPC 协助预热：本地按线上域名渲染整站 FPC 叶面并推送到线上暂存世代后原子切换；管理「让别人协助」与「帮别人预热」两个方向。',
    ['Weline_Framework', 'Weline_Theme', 'Weline_Websites']
);
