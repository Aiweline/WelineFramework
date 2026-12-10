<?php
/**
 * Weline_CustomerService 模块事件定义文件
 * 
 * 本文件定义了 Weline_CustomerService 模块提供的所有事件
 */

return [
    'Weline_CustomerService::translate' => [
        'name' => __('客服消息翻译'),
        'description' => __('客服模块通过此事件请求翻译服务。事件数据包含待翻译文本、源语言、目标语言等。翻译模块可以监听此事件并提供翻译服务。'),
        'doc' => '翻译事件.md',
    ],
    'Weline_CustomerService::chat_message_created' => [
        'name' => __('客服消息已创建'),
        'description' => __('ChatService::sendMessage 落库后派发；载荷含 session_id / message_id / sender_type / sender_id / content / session_token / customer_id / guest_email，供 AI 席位等订阅方做入站编排。'),
        'doc' => 'doc/event/chat_message_created.md',
    ],
];

