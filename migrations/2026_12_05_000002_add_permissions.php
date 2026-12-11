<?php

declare(strict_types=1);

use Flarum\Database\Migration;
use Flarum\Group\Group;

// Moderators manage schedules by default; the admin changes it on the Permissions page.
return Migration::addPermissions([
    'ernestdefoe-encore.manage' => Group::MODERATOR_ID,
]);
