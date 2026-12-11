<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Who may use the Tenant Exit screens. Only the landing page is a registered menu entry, so the access
 * checker alone leaves every other /tenant-exit/... address open; this applies the landing-page grant
 * to all of them.
 */
class TenantExitAccess
{
    public const PAGE = '/tenant-exit';

    /**
     * Whether the user's active role has been granted the Tenant Exit page. The role is the first one on
     * the account, the same one the sidebar and the access checker use.
     *
     * @param User $user
     */
    public static function allows(User $user): bool {
        if ($user->block) {
            return false;
        }
        $roleId = (int) DB::table('cb_role_user')->where('user_id', $user->id)->value('role_id');

        return $roleId > 0 && TenantReviewAccess::roleHasPage($roleId, self::PAGE);
    }
}
