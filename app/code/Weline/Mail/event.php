<?php

declare(strict_types=1);

/**
 * Events dispatched by Weline_Mail.
 */
return [
    'Weline_Mail::mail_message_sent' => [
        'name' => __('企业邮箱邮件已发送'),
        'description' => __('后台代发或鉴权发信成功后派发；可携带 source / source_id 供业务闭环。'),
        'doc' => 'doc/event/mail_message_sent.md',
    ],
    'Weline_Mail::mail_inbound' => [
        'name' => __('企业邮箱收到来信'),
        'description' => __('mail:inbound:pull（控制台或 cron）拉取到未读来信后逐封派发；载荷含 account_id / mailbox / remote_id / message_id / from_email / from_name / to / subject / body / received_at，供业务侧回绑与入站编排。'),
        'doc' => 'doc/event/mail_inbound.md',
    ],
];
