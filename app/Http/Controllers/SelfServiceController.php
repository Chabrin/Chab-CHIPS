<?php

namespace App\Http\Controllers;

use Exception;
use App\Models\Staff;
use App\Services\ErrorDispatcher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Request;

class SelfServiceController extends Controller
{
    public function myPayslip()
    {
        try {
            $staff = auth()->user()->linkedStaff();

            if (!$staff) {
                return view('self-service.my-payslip', [
                    'staffLinked' => false,
                    'staffId'     => null,
                    'staffName'   => null,
                ]);
            }

            return view('self-service.my-payslip', [
                'staffLinked' => true,
                'staffId'     => $staff->id,
                'staffName'   => $staff->full_names ?? auth()->user()->name,
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            return redirect()->back()->with('error', 'Failed to load payslip page.');
        }
    }

    /**
     * Show the logged-in user's leave page, with their annual leave schedule for the year.
     */
    public function myLeave() {
        try {
            $staff = auth()->user()->linkedStaff();
            $currentYear = date('Y');

            $annualPlan = $staff
                ? \App\Models\LeaveCalendarPlan::with(['leaveType', 'slots'])
                    ->where('employee_id', $staff->id)
                    ->whereYear('start_date', $currentYear)
                    ->whereHas('leaveType', function ($q) {
                        $q->where('type_name', 'ILIKE', '%annual%')
                            ->orWhere('type_name', 'ILIKE', '%normal%');
                    })
                    ->first()
                : null;

            return view('self-service.my-leave', [
                'staff' => $staff,
                'staffLinked' => (bool) $staff,
                'handoverStaff' => $staff ? app(\App\Services\Leave\LeaveApplicationNotifications::class)->handoverStaff($staff)
                    : collect(),
                'staffId' => $staff?->id,
                'staffName' => $staff?->full_names ?? auth()->user()->name,
                'annualPlan' => $annualPlan,
                'currentYear' => $currentYear,
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            return redirect()->back()->with('error', 'Failed to load leave page.');
        }
    }

     public function showSelf()
    {
        try {
            // Resolve the staff record linked to the authenticated user.
            $user = Auth::user();
    
            // A login is tied to a staff record through the link table or directly
            $staffId = app(\App\Services\Discipline\DisciplineAccess::class)->staffId($user);

            if (! $staffId) {
                return redirect()->back()->with('error', 'No staff record is linked to your account.');
            }
    
            $staff = Staff::with([
                'department',
                'position',
                // Discipline cases visible to the employee (step >= 7 is filtered in the view,
                // but we still eager-load all cases so the collection is available).
                'disciplineCases' => function ($query) {
                    $query->with([
                        'incidentReports',
                        'showCauseNotice',
                        'employeeResponse',
                        'deadlineExtensions',
                        'hearings',
                        'outcome',
                        'appeals',
                    ])->orderBy('date_time', 'desc');
                },
                'incidentReports',
                'investigationsAssigned',
                'witnessStatements',
            ])->findOrFail($staffId);
    
            // Cases sent to this person as head of department: they are not on the Discipline Tracker menu unless their role has it
            $headCases = \App\Models\DisciplineCase::with('staff:id,full_names')->where('head_staff_id', $staffId)->where('staff_id', '!=', $staffId)
                ->orderByDesc('date_time')->get();

            return view('self-service.my-disciplinary-cases', compact('staff', 'headCases'));
    
        } catch (\Exception $e) {
            Log::error('Error loading self disciplinary page: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Unable to load your disciplinary records.');
        }
    }
}
