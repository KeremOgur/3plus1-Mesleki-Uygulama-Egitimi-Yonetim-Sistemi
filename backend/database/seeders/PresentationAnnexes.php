<?php
namespace Database\Seeders;

use App\Domain\Records;
use Carbon\CarbonImmutable;

trait PresentationAnnexes
{
    private function annexes(): void
    {
        // The marker and samples are committed in one transaction.
        if (Records::query('documents')->where('object_key','demo/program-isolation/ekler.txt')->exists()) return;
        $term = Records::query('academic_terms')->where('code','DEMO-EĞİTİM')->firstOrFail();
        $p = Records::query('placements')->where('term_id',$term->id)->oldest()->firstOrFail();
        $c = Records::scope($p);
        $program = $p->only(['institution_id','program_id']);
        $student = Records::get('students',$p->student_id);
        $site = Records::get('offers',$p->offer_id)->site_id;
        $start = CarbonImmutable::parse($p->starts_on);
        $day = $start->toDateString();
        $doc = $this->document($program,'programs',$p->program_id,'ekler')->id;
        $outcome = Records::query('learning_outcomes')->where($program)->where('code','ÖK-1')->firstOrFail()->id;
        $risk = Records::query('risk_plans')->where('site_id',$site)->firstOrFail();
        $item = Records::query('risk_items')->where('risk_plan_id',$risk->id)->firstOrFail();
        $approved = ['state'=>'onaylandi'];
        $plan = $this->record('learning_plans',$c+['revision'=>1],[
            'prepared_on'=>$day,'total_hours'=>900,'workplace_hours'=>600,'report_portfolio_hours'=>300,
            'orientation_hours'=>4,'student_signed_document_id'=>$doc,'trainer_signed_document_id'=>$doc,'adviser_signed_document_id'=>$doc,
        ]);
        if ($plan->wasRecentlyCreated) $this->record('plan_outcomes',$c+['plan_id'=>$plan->id,'outcome_id'=>$outcome],[
            'activity'=>'Çalışma ortamını kurma ve test etme','expected_hours'=>600,'rubric_code'=>'R-1',
            'planned_weeks'=>range(1,15),'evidence_sources'=>['Haftalık rapor','Eğitici gözlemi'],
        ]);
        $topics = ['İSG ve atölye tanıtımı','Donanım kontrolü','Sistem kurulumu','Ağ yapılandırması','Yetki kontrolü',
            'Yedekleme','Geri yükleme','Test ortamı','Arayüz kurulumu','Veri doğrulama','Hata takibi','Birim testleri',
            'Kabul testi','Kullanım kılavuzu','Proje teslimi'];
        foreach ($topics as $i=>$topic) {
            $date = $start->addWeeks($i);
            $week = $c+['week_no'=>$i+1];
            if ($plan->wasRecentlyCreated) $this->record('weekly_plan_tasks',$week+['plan_id'=>$plan->id],[
                'outcome_id'=>$outcome,'risk_item_id'=>$item->id,'activity'=>$topic,'expected_hours'=>40,
                'completion'=>'tam','trainer_approved'=>true,'expected_evidence'=>'Uygulama raporu',
            ]);
            $report = $this->record('weekly_reports',$week+['revision'=>1],[
                'week_start'=>$date->toDateString(),'week_end'=>$date->addDays(6)->toDateString(),'unit'=>'Teknik servis',
                'activity_text'=>$topic.' çalışmasını eğitici gözetiminde tamamladım.',
                'knowledge_skills'=>'Kontrol listesiyle sonuçları doğruladım.','problems_solutions'=>'Eksik adımları tekrarladım.',
                'trainer_review'=>'Görev tamamlandı.','adviser_review'=>'Kazanımla uyumlu.',
            ]);
            if ($report->wasRecentlyCreated) $this->record('report_outcomes',$c+['report_id'=>$report->id,'outcome_id'=>$outcome],[]);
            if ($report->wasRecentlyCreated) $report->update(['state'=>'danisman_onayi']);
            $this->record('inspections',$c+['inspected_at'=>$date->addDays(2)->setTime(10,0)],$approved+[
                'mode'=>'yuz_yuze','workplace_inspection'=>true,'unannounced'=>false,'findings'=>$topic.' plana uygun.',
                'actions'=>'Haftalık rapora sonuçları ekleyin.','criteria_scores'=>[5,4,4,5,4,5],'document_id'=>$doc,
            ]);
        }
        if ($plan->wasRecentlyCreated) $plan->update($approved);
        $this->record('portfolio_evidence',$c+['outcome_id'=>$outcome,'document_id'=>$doc],$approved+[
            'evidence_type'=>'rapor','protected_material'=>false,'self_assessment'=>3,'description'=>'Kurulum ve test raporu',
            'consent_reference'=>'DEMO paylaşım izni',
        ]);
        $this->record('self_assessments',$c+['outcome_id'=>$outcome,'phase'=>'donem_sonu'],$approved+[
            'level'=>3,'transferable_competencies'=>array_fill(0,10,['value'=>3]),
            'reflection_answers'=>['Ortam kurdum.','Ağ ayarlarını öğrendim.','Testlerle hataları buldum.','Ekiple çalıştım.','Otomasyonu geliştireceğim.'],
            'portfolio_checklist'=>array_fill(0,13,['value'=>true]),'portfolio_integrity'=>'yeterli',
            'evidence_consistency'=>'tutarli','adviser_feedback'=>'Çalışmalar kazanımla uyumlu.',
        ]);
        $this->record('nonconformities',$c+['description'=>'DEMO • Çalışma alanı etiketleri eksik.'],[
            'type'=>'diger','occurred_at'=>$start->addWeek(),'proposed_action'=>'Etiketleri yenileme','authorized_failure'=>false,
        ]);
        $this->record('incidents',$c+['description'=>'DEMO • Geçiş yolunda kablo fark edildi.'],[
            'type'=>'ramak_kala','occurred_at'=>$start->addWeeks(2),'location'=>'Atölye','witnesses'=>[['name'=>'Eğitici','contact'=>'Atölye']],
            'first_response'=>'Geçiş yolu boşaltıldı.','official_notification_status'=>'yapilacak',
        ]);
        $this->record('feedback',$c+['created_by'=>$student->user_id,'comments'=>'Denetimlerde verilen öneriler yararlıydı.'],[
            'source_role'=>'ogrenci','items'=>[5,4,5,4,5],'state'=>'gonderildi',
        ]);

        foreach (['bolum','mue'] as $stage) {
            $decision = $this->record('decisions',$c+['decision_no'=>'DEMO-EK13-'.$stage,'target_id'=>$p->id],[
                'stage'=>$stage,'target_type'=>'placements','decision_on'=>$day,'meeting_date'=>$day,'document_id'=>$doc,
                'outcome'=>'onay','reason'=>'Çevrim içi görüşme örneği','members_count'=>3,'attendees_count'=>3,
                'votes_for'=>3,'votes_against'=>0,'chair_vote_for'=>true,
            ]);
        }
        if (!$p->online_decision_id && !Records::query('online_records')->where('placement_id',$p->id)->exists()
            && !Records::query('decisions')->where('target_id',$p->id)->where('stage','bolum')->where('decision_no','!=','DEMO-EK13-bolum')->exists()) {
            $p->online_decision_id=$decision->id;
            $p->save();
            $this->record('online_records',$c+['decision_id'=>$decision->id],$approved+[
                'occurred_at'=>$start->addWeeks(4),'platform'=>'DEMO toplantı odası','participants'=>[['name'=>$student->student_no,'role'=>'Öğrenci'],['name'=>'Selin Aydın','role'=>'Danışman']],
                'summary'=>'İlk dört haftanın raporları incelendi.','next_steps'=>'Test sonuçlarını portfolyoya ekleme','document_id'=>$doc,
            ]);
        }
        $this->rehearsal($p,$term);
        $this->financeExamples($p,$student,$doc,$start);
        foreach (['2025'=>[15,10,15,7,10,4,4,5],'2026'=>[18,14,18,9,13,5,5,8]] as $year=>$scores) {
            $this->record('company_performance',$program+['company_id'=>$p->company_id,'site_id'=>$site,'academic_year'=>(string)$year],
                $approved+['created_at'=>$year.'-12-01 12:00:00','criterion_scores'=>$scores,'total_score'=>array_sum($scores),'previous_score'=>$year===2026?70:null,
                'authorization_years'=>$year===2026?3:1,'authorization_until'=>$year===2026?'2029-12-31':'2026-12-31',
                'evidence_documents'=>[['document_id'=>$doc]]]);
        }
        if ($missing=app(\App\Domain\Eligibility::class)->ready($p)) {
            throw new \RuntimeException(implode(', ', $missing));
        }
        $this->record('annual_reports',$program+['academic_year'=>'2026–2027'],[
            'statistics'=>[['indicator'=>'Öğrenci','value'=>1,'explanation'=>'Eğitim dönemi']],
            'outcome_attainment'=>[['program_output_id'=>Records::get('learning_outcomes',$outcome)->program_output_id,
                'students_above_60_percent'=>100,'target_percent'=>80,'target_met'=>true]],
            'stakeholder_feedback'=>[['stakeholder'=>'Öğrenci','score'=>4.6,'explanation'=>'Düzenli geri bildirim']],
            'inspection_summary'=>[['activity'=>'Yüz yüze denetim','planned'=>15,'completed'=>15,'explanation'=>'Her hafta']],
            'ohs_statistics'=>[['indicator'=>'Ramak kala','value'=>1,'action'=>'Geçiş alanı açıldı.']],
            'root_causes'=>[['problem'=>'Takılma riski','source'=>'Atölye','impact'=>'Düşük','root_cause'=>'Kablo düzeni']],
            'previous_actions_effects'=>[['action'=>'Kablo kanalı','status'=>'Tamamlandı','evidence'=>'Denetim','due_on'=>$day]],
            'conclusion'=>'Atölyede haftalık güvenlik kontrolü sürdürülecek.',
        ]);
    }

    // A blank placement for data entry, separate from the completed example.
    private function rehearsal($original,$term): void
    {
        $start=today()->startOfWeek();
        $end=$start->copy()->addWeeks(15)->subDay();
        $period=$this->record('academic_terms',['institution_id'=>$term->institution_id,'code'=>'DEMO-PROVA'],[
            'starts_on'=>$start->toDateString(),'ends_on'=>$end->toDateString(),
            'application_deadline'=>$start,'preference_opens_at'=>$start->copy()->subWeek(),'preference_deadline'=>$start,
            'placement_appeal_deadline'=>today()->addWeeks(2),'academic_year_end'=>$term->academic_year_end,
            'next_year_starts_on'=>$term->next_year_starts_on,'pass_threshold'=>60,
            'letter_grade_rules'=>$term->letter_grade_rules,'holiday_dates'=>[],'state'=>'acik',
        ]);
        $scope=$original->only(['institution_id','program_id'])+['term_id'=>$period->id];
        $source=Records::get('offers',$original->offer_id);
        $offer=$this->record('offers',$scope+['site_id'=>$source->site_id],
            $source->only(array_merge(['company_id','state'],array_keys(config('domain.offers.fields')))));
        $scope['student_id']=$original->student_id;
        $application=$this->record('applications',$scope,Records::get('applications',$original->application_id)
            ->only(array_merge(['state'],array_keys(config('domain.applications.fields')))));
        $p=$this->record('placements',$scope+['application_id'=>$application->id],[
            'company_id'=>$source->company_id,'offer_id'=>$offer->id,'starts_on'=>$period->starts_on,'ends_on'=>$period->ends_on,
            'credited_minutes'=>0,'credited_outcomes'=>[],'reason'=>'DEMO — boş form provası','state'=>'ilan_edildi',
        ]);
        $adviser=Records::query('role_assignments')->where('role','akademik_danisman')->firstOrFail();
        $valid=['valid_from'=>$period->starts_on,'valid_until'=>$period->ends_on,'state'=>'aktif'];
        $this->record('adviser_assignments',$scope+['user_id'=>$adviser->user_id],$valid);
        $this->record('trainer_assignments',Records::scope($p)+['trainer_id'=>$offer->trainer_id],$valid);
    }

    private function financeExamples($p,$student,string $doc,CarbonImmutable $start): void
    {
        // A checksum-valid all-zero domestic account, only in the synthetic schema.
        $iban = 'TR47'.str_repeat('0',22);
        if (!$student->iban) {
            $student->iban=$iban;
            $student->save();
        }
        if ($student->iban!==$iban) return;
        $policy=$this->record('financial_policies',['institution_id'=>$p->institution_id,'revision'=>1],[
            'valid_from'=>$start->toDateString(),'valid_until'=>$start->addYear()->toDateString(),'net_minimum_wage'=>20000,
            'minimum_wage_rate'=>0.3,'contribution_extension_confirmed'=>true,'contribution_under20'=>0.66,'contribution_20plus'=>0.33,
            'legal_reference_document_id'=>$doc,'state'=>'onaylandi',
        ]);
        $month=$start->addMonth()->startOfMonth();
        $payment=$month->addMonth()->toDateString();
        $c=Records::scope($p);
        $pay=$this->record('payroll',$c+['month'=>$month->format('Y-m')],[
            'personnel_count'=>20,'worked_days'=>22,'net_paid'=>6000,'gross_paid'=>6000,'payment_on'=>$payment,
            'student_iban'=>$iban,'bank_account_student_owned'=>true,'receipt_document_id'=>$doc,'payroll_document_id'=>$doc,
            'financial_policy_id'=>$policy->id,'reported_on'=>$payment,'minimum_due'=>6000,'state_contribution'=>1980,
            'employer_share'=>4020,'state'=>'onaylandi',
        ]);
        $this->record('fund_contributions',$c+['payroll_id'=>$pay->id],[
            'aphb_document_id'=>$doc,'student_certificate_id'=>$doc,'reported_on'=>$payment,'claimed_months'=>1,
            'declaration_accepted'=>true,'bank_branch'=>'DEMO Merkez','attachments_checklist'=>[['document'=>'Puantaj','available'=>true,'reference'=>'EK-12'],['document'=>'Öğrenci belgesi','available'=>true,'reference'=>'DEMO']],
            'total_claim'=>$pay->state_contribution,
        ]);
    }
}
