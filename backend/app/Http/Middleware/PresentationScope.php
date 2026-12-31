<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class PresentationScope
{
    public function handle(Request $request, Closure $next)
    {
        // The public rehearsal permits only the simulated academic workflow.
        if (app()->environment('presentation')) {
            abort_if($request->is('api/*'), 403);
            if (!$request->isMethodSafe() && !$request->is('giris','gorev','cikis')) {
                $allowed = [
                    'applications','preferences','interviews','academic_terms','term_programs',
                    'placements','weekly_reports','report_outcomes','adviser_assignments',
                    'trainer_assignments','insurance_records','ohs_records','declarations',
                    'learning_plans','plan_outcomes','weekly_plan_tasks','attendance',
                    'inspections','self_assessments','presentations','rubric_versions','rubric_evaluations',
                    'success_results','portfolio_evidence','training_file_deliveries','program_outputs',
                    'learning_outcomes','risk_plans','risk_items','matching_policies','offers','companies',
                    'company_sites','company_assessments','trainer_qualifications','protocols','protocol_scopes',
                    'change_control','nonconformities','incidents','payroll','financial_policies',
                    'online_records','feedback','fund_contributions','annual_reports','company_performance',
                    'improvement_actions','change_requests','appeals',
                ];
                if (!preg_match('~^portal-api/v1/(students/[^/]+/confirm-profile$|applications/|matching-runs(?:/|$)|placements/|publications$|appeals$|change-requests/|board-decisions/|directorate-approvals/|notifications/)~', $request->path())
                    && !($request->is('portal-api/v1/resources/*') && in_array($request->segment(4), $allowed, true))) {
                    abort(403, 'Sunum ortamında bu işlem kapalıdır.');
                }
            }
        }
        return $next($request);
    }
}
