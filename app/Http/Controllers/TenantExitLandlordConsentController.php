<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

class TenantExitLandlordConsentController extends Controller
{
    public function retired(): Response
    {
        return response('Landlord consent is no longer required for tenant exit refunds. No action is needed.', 410);
    }
}
