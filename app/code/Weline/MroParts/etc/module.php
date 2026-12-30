<?php

declare(strict_types=1);

return [
    'name' => 'Weline_MroParts',
    'version' => '1.0.0',
    'requires' => [
        'Weline_Framework' => '*',
        'Weline_Websites' => '*',
        'Weline_Product' => '*',
        'Weline_Seo' => '*',
        'Weline_Theme' => '*',
        'Weline_ModuleRouter' => '*',
    ],
    'provides' => [
        'theme.public_route.mro' => \Weline\MroParts\Controller\Router::class,
    ],
];
