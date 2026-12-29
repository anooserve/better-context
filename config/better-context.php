<?php

return [
    'tags_table' => 'better_context_tags',
    'pending_table' => 'better_context_pending_ops',

    // Protection: the newest N messages are never dropped; when set,
    // protected_tokens also caps the protected tail by estimated tokens
    // (whichever stops first).
    'protected_messages' => 6,
    'protected_tokens' => null,

    // Skeleton drops: recent tool calls with arguments at or under this
    // byte size keep the call and stub the result instead of removing it.
    'skeleton_window' => 20,
    'skeleton_max_input_bytes' => 1024,
];
