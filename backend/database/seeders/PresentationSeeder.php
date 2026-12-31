<?php

namespace Database\Seeders;

use App\Domain\{Eligibility, Records};
use App\Models\DomainRecord;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\{DB, Storage, Validator};

class PresentationSeeder extends Seeder
{
    use PresentationAnnexes;

    public const PROGRAMS = [
        'bilgisayar' => ['department' => 'DEMO Bilişim Bölümü', 'program' => 'DEMO Bilgisayar Programcılığı', 'company' => 'DEMO Fırat Yazılım Atölyesi', 'sites' => ['Yazılım Geliştirme', 'Ağ ve Sistem', 'Teknik Servis']],
    ];

    private function record(string $type, array $identity, array $data): DomainRecord
    {
        // Existing records, including manually entered preferences, are never reset.
        if ($existing = Records::query($type)->where($identity)->first()) {
            return $existing;
        }
        $data = array_merge($identity, $data);
        $rules = array_map(fn ($field) => $field['rules'], config("domain.$type.fields"));
        Validator::make($data, $rules)->validate();
        return Records::create($type, $data);
    }

    private function document(array $scope, string $targetType, string $targetId, string $key): DomainRecord
    {
        // Synthetic metadata; no production document, signature or scanner is used.
        $objectKey = "demo/program-isolation/$key.txt";
        $bytes = "DEMO — sentetik belge; resmî imza, kurum kararı veya gerçek yeterlilik belgesi değildir.\n$key\n";
        $disk = Storage::disk('local');
        if (!$disk->exists($objectKey) && !$disk->put($objectKey, $bytes, 'private')) {
            throw new \RuntimeException('Sentetik demo belgesi kaydedilemedi.');
        }
        return $this->record('documents', $scope + ['object_key' => $objectKey], [
            'target_type' => $targetType, 'target_id' => $targetId, 'original_name' => "DEMO-$key.txt",
            'mime' => 'text/plain', 'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
            'scan_status' => 'temiz', 'classification' => 'kurum_ici', 'retention_start_event' => 'sentetik_demo',
            'retention_until' => now()->addYears(5)->toDateString(), 'legal_hold' => false, 'state' => 'kayitli',
        ]);
    }

    /** A separate, synthetic final-week placement keeps the new application slot empty. */
    private function educationExample(DomainRecord $admission, DomainRecord $offer, DomainRecord $student,
        array $users, DomainRecord $boardDoc, string $start): void
    {
        $program = ['institution_id'=>$student->institution_id, 'program_id'=>$student->program_id];
        $end = today()->endOfWeek()->toDateString();
        $term = $this->record('academic_terms', ['institution_id'=>$student->institution_id, 'code'=>'DEMO-EĞİTİM'], [
            'starts_on'=>$start, 'ends_on'=>$end, 'application_deadline'=>$start, 'preference_opens_at'=>\Carbon\CarbonImmutable::parse($start)->subWeek(),
            'preference_deadline'=>$start, 'academic_year_end'=>$admission->academic_year_end,
            'next_year_starts_on'=>$admission->next_year_starts_on, 'pass_threshold'=>60,
            'letter_grade_rules'=>$admission->letter_grade_rules, 'holiday_dates'=>[], 'state'=>'acik',
        ]);
        $scope = $program + ['term_id'=>$term->id];
        $trainingOffer = $this->record('offers', $scope + ['site_id'=>$offer->site_id],
            $offer->only(array_merge(['company_id','state'],array_keys(config('domain.offers.fields')))));
        $studentScope = $scope + ['student_id'=>$student->id];
        $application = $this->record('applications', $studentScope, [
            'district'=>'Merkez', 'transport_declaration'=>'DEMO servis', 'course_conditions'=>['demo'=>true],
            'gpa_snapshot'=>$student->gpa, 'gpa_source'=>'DEMO', 'gpa_recorded_at'=>now(), 'eligibility'=>'uygun', 'state'=>'uygun',
        ]);
        $placement = $this->record('placements', $studentScope + ['application_id'=>$application->id], [
            'company_id'=>$offer->company_id, 'offer_id'=>$trainingOffer->id, 'starts_on'=>$start, 'ends_on'=>$end,
            'credited_minutes'=>0, 'credited_outcomes'=>[], 'reason'=>'DEMO — dönem sonu işlemleri için sentetik yerleştirme.', 'state'=>'ilan_edildi',
        ]);
        $context = Records::scope($placement);
        $assignmentEnd = $admission->ends_on;
        $this->record('adviser_assignments', $studentScope + ['user_id'=>$users['akademik_danisman']->id],
            ['valid_from'=>$start, 'valid_until'=>$assignmentEnd, 'state'=>'aktif']);
        $this->record('trainer_assignments', $context + ['trainer_id'=>$offer->trainer_id],
            ['valid_from'=>$start, 'valid_until'=>$assignmentEnd, 'state'=>'aktif']);

        // Program-scoped samples are reusable on the next admission's placement.
        foreach (['sigorta','isg-egitimi','kkd','EK-8','EK-10','sunum','portfolyo'] as $name) {
            $documents[$name] = $this->document($program, 'programs', $student->program_id, $name)->id;
        }
        $this->record('insurance_records', $context, [
            'starts_on'=>$start, 'ends_on'=>$end, 'entry_document_id'=>$documents['sigorta'],
            'submitted_to_company_on'=>$start, 'general_health_required'=>false, 'premium_paid'=>true,
            'documents_complete'=>true, 'state'=>'onaylandi',
        ]);
        $this->record('ohs_records', $context, [
            'trained_on'=>$start, 'hours'=>4, 'trainer_name'=>$users['egitici']->name, 'risks_explained'=>'DEMO atölye oryantasyonu',
            'ppe_items'=>['Örnek koruyucu ekipman'], 'emergency_orientation'=>true, 'training_document_id'=>$documents['isg-egitimi'],
            'ppe_delivery_document_id'=>$documents['kkd'], 'state'=>'onaylandi',
        ]);
        foreach (['EK-8','EK-10'] as $form) {
            $this->record('declarations', $context + ['form_code'=>$form], ['text_version'=>config('forms.version'),
                'accepted'=>true, 'signed_document_id'=>$documents[$form], 'accepted_at'=>$start, 'state'=>'kayitli']);
        }
        if ($missing = app(Eligibility::class)->ready($placement)) {
            throw new \RuntimeException(implode(', ', $missing));
        }

        $output = $this->record('program_outputs',$program + ['code'=>'PÇ-1'], [
            'description'=>'Teknik sorunları analiz ederek belgeler.', 'target_percent'=>80, 'board_document_id'=>$boardDoc->id,
        ]);
        foreach (['Kurulum yapar','Bileşenleri test eder','Çözümü belgeler'] as $index=>$description) {
            $outcomes[] = $this->record('learning_outcomes', $program + ['code'=>'ÖK-'.($index+1)],
                ['program_output_id'=>$output->id,'description'=>$description,'tyyc_component'=>'beceri']);
        }
        $rubric = $this->record('rubric_versions', $program + ['code'=>'DEMO-R1'], [
            'revision'=>1,'criteria'=>['Uygulama doğruluğu'],'levels'=>array_map(fn($level)=>[
                'name'=>'Düzey '.$level,'behavior'=>['Rehberlik ister','Yardımla uygular','Bağımsız uygular','Gerekçelendirir'][$level-1],
            ],range(1,4)), 'board_document_id'=>$boardDoc->id, 'state'=>'onaylandi',
        ]);
        $company = ['institution_id'=>$student->institution_id,'company_id'=>$offer->company_id];
        $team = [];
        foreach (['egitici','koordinator','akademik_danisman','isletme_yetkilisi','program_baskani'] as $role) {
            $team[] = ['name'=>$users[$role]->name, 'role'=>$role];
        }
        $risk = $this->record('risk_plans', $company + ['site_id'=>$offer->site_id], [
            'assessed_on'=>$start,'renewal_on'=>$assignmentEnd,'team'=>$team,'general_assessment_current'=>true,
            'hazard_checklist'=>array_fill(0,16,['value'=>'Uygun','probability'=>1,'severity'=>2]),
            'emergency_scenarios'=>array_fill(0,6,['value'=>'Çalışmayı durdur','responsible'=>'Eğitici','notify'=>'Koordinatör','permanent_solution'=>'Ekipmanı kontrol et']),
            'emergency_contacts'=>[['name'=>'DEMO görevli','role'=>'Eğitici','phone'=>'000 000 00 00']],
            'nearest_exit'=>'Atölye çıkışı','assembly_area'=>'Bahçe','first_aid_location'=>'Giriş','extinguisher_location'=>'Kapı',
            'orientation_on'=>$start,'orientation_hours'=>4,'student_units'=>'Atölye','signed_document_id'=>$boardDoc->id,
            'orientation_document_id'=>$documents['isg-egitimi'],'state'=>'onaylandi',
        ]);
        $this->record('risk_items',$company + ['risk_plan_id'=>$risk->id,'activity'=>'Denetimli kurulum'], [
            'hazard'=>'Kablo','possible_result'=>'Takılma','controls'=>'Çalışma alanı düzeni','probability'=>1,'severity'=>2,
            'residual_probability'=>1,'residual_severity'=>1,'mitigation_completed'=>true,'direct_supervision'=>true,
            'responsible_user_id'=>$users['egitici']->id,'due_on'=>$start,
        ]);
        foreach (range(0,14) as $week) {
            foreach (range(0,4) as $day) {
                $date = \Carbon\CarbonImmutable::parse($start)->addWeeks($week)->addDays($day)->toDateString();
                $this->record('attendance', $context + ['date'=>$date], ['planned_minutes'=>480,'attended_minutes'=>480,
                    'mark'=>'V','shift_type'=>'gunduz','trainer_approved'=>true,'adviser_reviewed'=>true,'state'=>'onaylandi']);
            }
        }
        foreach (['is_yeri','danisman','dosya_portfolyo','sunum'] as $source) {
            foreach (['mesleki','problem','takim','etik','isg','belgeleme'] as $area) {
                $this->record('rubric_evaluations', $context + ['source'=>$source,'area'=>$area,'revision'=>1], [
                    'rubric_id'=>$rubric->id,'outcome_id'=>$outcomes[0]->id,'criterion_values'=>[80],'level'=>3,
                    'behavior_evidence'=>'DEMO — görevi bağımsız tamamlar.','score'=>80,'evidence_document_id'=>$documents['portfolyo'],
                    'workplace_criteria_scores'=>$source==='is_yeri'?array_fill(0,12,80):null,'state'=>'onaylandi',
                ]);
            }
        }
        $this->record('presentations',$context,['presented_on'=>today()->toDateString(),'criteria_scores'=>array_fill(0,5,80),
            'document_id'=>$documents['sunum'],'commission_member_id'=>$users['bolum_komisyon']->id,'comments'=>'DEMO örnek sunum','state'=>'onaylandi']);
        $this->record('training_file_deliveries',$context,['paper_delivered_on'=>today()->toDateString(),
            'electronic_delivered_on'=>today()->toDateString(),'electronic_document_id'=>$documents['portfolyo'],
            'trainer_approval_document_id'=>$documents['portfolyo'],'state'=>'onaylandi']);
    }

    public function run(): void
    {
        if (!app()->environment('presentation') || config('app.url') !== 'https://mueproject.onrender.com'
            || DB::scalar('select current_schema()') !== 'mue_sunum11') {
            throw new \RuntimeException('This fixture requires the isolated presentation service.');
        }
        DB::transaction(function () {
            DB::select('SELECT pg_advisory_xact_lock(?)', [2026100901]);
            Records::auditContext(null, null, 'Kalıcı sentetik program izolasyonu demosu; resmî akademik karar değildir.');
            if (User::count() || Records::query('institutions')->exists()) {
                if (User::count() !== 11 || User::where('external_subject','like','mue-demo:sim11:%')->count() !== 11 ||
                    Records::query('institutions')->count() !== 1 || !Records::query('institutions')->where('code','DEMO-MUE')->exists()) {
                    throw new \RuntimeException('Refusing to use a non-presentation database.');
                }
                foreach (Records::query('documents')->where('object_key','like','demo/program-isolation/%')->get() as $doc) {
                    $key = pathinfo($doc->object_key, PATHINFO_FILENAME);
                    $this->document(Records::scope($doc), $doc->target_type, $doc->target_id, $key);
                }
                $this->annexes();
                return;
            }
            $people=json_decode(file_get_contents(__DIR__.'/roller.json'),true);
            $password = base64_decode((string)getenv('PRESENTATION_VERIFIER'), true);
            if (!$password || password_get_info($password)['algoName'] !== 'bcrypt') {
                throw new \RuntimeException('Missing presentation password verifier.');
            }
            foreach($people as [$role,$title,$name,$id]){
                $u=User::create(['name'=>$name,'email'=>$id.'@demo.mue.invalid','password'=>$password,'active'=>true]);
                $u->forceFill(['external_subject'=>'mue-demo:sim11:'.$role])->save();
                $users[$role]=$u;
            }
            $institution = $this->record('institutions', ['code' => 'DEMO-MUE'], ['name' => 'DEMO — Sentetik MYO']);
            $scope = ['institution_id' => $institution->id];
            $existingProgram = Records::query('programs')->where($scope)->where('code', 'DEMO-ISO-bilgisayar')->first();
            $existingOffer = $existingProgram ? Records::query('offers')->where('program_id', $existingProgram->id)->first() : null;
            $term = $existingOffer ? Records::get('academic_terms', $existingOffer->term_id) : Records::query('academic_terms')->where($scope)->where('code', 'like', 'DEMO-%')
                ->where('state', 'acik')->where('preference_opens_at', '<=', now())->where('preference_deadline', '>', now())
                ->orderByDesc('starts_on')->first();
            if (!$term) {
                $start = today()->startOfWeek()->addWeeks(5);
                $end = $start->copy()->addWeeks(14)->addDays(4);
                $term = $this->record('academic_terms', $scope + ['code' => 'DEMO-BAŞVURU-'.today()->format('Y-m-d')], [
                    'starts_on' => $start->toDateString(), 'ends_on' => $end->toDateString(),
                    'application_deadline' => now()->addWeeks(3), 'placement_appeal_deadline' => now()->addWeeks(6), 'preference_opens_at' => now()->subDay(), 'preference_deadline' => now()->addWeeks(4),
                    'academic_year_end' => $end->copy()->addMonths(5)->toDateString(), 'next_year_starts_on' => $end->copy()->addMonths(8)->toDateString(),
                    'pass_threshold' => 60, 'letter_grade_rules' => [['minimum' => 60, 'letter' => 'CC'], ['minimum' => 0, 'letter' => 'FF']],
                    'holiday_dates' => [], 'state' => 'acik',
                ]);
            }
            $practiceStart = today()->startOfWeek()->subWeeks(14)->toDateString();
            foreach (self::PROGRAMS as $key => $definition) {
                $department = $this->record('departments', $scope + ['code' => "DEMO-ISO-$key"], ['name' => $definition['department']]);
                $program = $this->record('programs', $scope + ['code' => "DEMO-ISO-$key"], [
                    'department_id' => $department->id, 'name' => $definition['program'], 'active_student_count' => 1,
                    'ects' => 30, 'workplace_hours' => 600, 'independent_hours' => 300, 'weeks' => 15,
                ]);
                $programScope = $scope + ['program_id' => $program->id];
                $termScope = $programScope + ['term_id' => $term->id];
                $user = $users['ogrenci'];
                $student = $this->record('students', ['user_id' => $user->id], $programScope + [
                    'student_no' => "DEMO-ISO-$key", 'gpa' => 3.2, 'gpa_scale' => 4, 'graduation_exception' => false,
                    'academic_source' => 'DEMO — sentetik akademik kayıt; OBS kullanılmadı', 'academic_fetched_at' => now(),
                    'academic_data' => ['demo' => true, 'semester' => 4, 'status' => 'aktif'], 'state' => 'aktif',
                ]);
                $studentScope = $termScope + ['student_id' => $student->id];
                $this->record('role_assignments', ['user_id' => $user->id, 'role' => 'ogrenci'], $programScope + ['student_id'=>$student->id] + [
                    'valid_from' => now()->subDay(), 'state' => 'aktif',
                ]);
                $boardDoc = $this->document($programScope, 'programs', $program->id, "$key-politika");
                $this->record('term_programs', $termScope, [
                    'active_student_count' => 1, 'semester' => 4, 'grouping_enabled' => false, 'board_document_id' => $boardDoc->id,
                    'cohort_rule' => 'DEMO — yalnız sentetik program öğrencisi.',
                    'preference_opens_at' => $term->preference_opens_at, 'preference_deadline' => $term->preference_deadline,
                ]);
                $this->record('matching_policies', $termScope + ['revision' => 1], [
                    'preference_weight' => .75, 'transport_weight' => .25, 'max_preferences' => count($definition['sites']),
                    'transport_rules' => [['max_minutes' => 30, 'score' => 100], ['max_minutes' => 60, 'score' => 70], ['score' => 40]],
                    'seed' => "demo-program-isolation-$key", 'time_limit_seconds' => 120, 'decision_document_id' => $boardDoc->id, 'state' => 'onaylandi',
                ]);
                foreach ($definition['sites'] as $index => $siteName) {
                    $tag = "$key-".($index + 1);
                    $company = $this->record('companies', $scope + ['tax_no' => "DEMO-$key"], [
                        'legal_name' => $definition['company'], 'organization_type' => 'ozel', 'sector' => $definition['program'], 'personnel_count' => 20,
                        'contact_name' => "DEMO $tag Yetkilisi", 'contact_title' => 'DEMO işletme yetkilisi', 'email' => "isletme.$tag@demo.mue.invalid",
                        'phone' => '000 000 00 00', 'address' => 'DEMO — sentetik adres; gerçek işyeri değildir.', 'state' => 'aktif',
                    ]);
                    $companyScope = $scope + ['company_id' => $company->id];
                    $site = $this->record('company_sites', $companyScope + ['name' => "DEMO $siteName Şubesi"], [
                        'province' => 'Elazığ', 'district' => 'DEMO Merkez', 'address' => 'DEMO — sentetik eğitim şubesi.',
                        'shuttle' => true, 'meal' => true, 'capacity_type' => 'ortak', 'total_capacity' => 5, 'hazard_class' => 'az_tehlikeli',
                    ]);
                    $trainerUser = $users['egitici'];
                    $qualificationDoc = $this->document($companyScope, 'companies', $company->id, "$tag-yeterlilik");
                    $ohsDoc = $this->document($companyScope, 'companies', $company->id, "$tag-isg");
                    $protocolDoc = $this->document($companyScope, 'companies', $company->id, "$tag-protokol");
                    $trainer = $this->record('trainer_qualifications', $companyScope + ['site_id' => $site->id, 'user_id' => $trainerUser->id], [
                        'field' => $definition['program'], 'degree' => 'lisans', 'experience_years' => 5,
                        'qualification_document_id' => $qualificationDoc->id, 'ohs_document_id' => $ohsDoc->id, 'certificates' => [],
                        'employment_started_on' => $practiceStart, 'duty_title' => 'DEMO mesleki eğitici', 'unit' => "DEMO $tag Eğitim Birimi",
                        'backup_trainer' => false, 'declaration_accepted' => true, 'state' => 'onaylandi',
                        'education_records' => [['institution' => 'DEMO Eğitim Kurumu', 'field' => $definition['program'], 'degree' => 'lisans']],
                        'experience_records' => [['institution' => $definition['company'], 'duty' => 'DEMO eğitici', 'started_on' => today()->subYears(5)->toDateString(), 'duration' => '5 yıl (sentetik)']],
                    ]);
                    $protocol = $this->record('protocols', $companyScope + ['number' => "DEMO-ISO-$tag"], [
                        'signed_document_id' => $protocolDoc->id, 'signed_on' => $practiceStart, 'valid_from' => $practiceStart,
                        'valid_until' => $term->ends_on, 'ip_rights_agreement' => 'DEMO — sentetik protokol metadata kaydı.', 'state' => 'aktif',
                    ]);
                    $this->record('protocol_scopes', ['protocol_id' => $protocol->id, 'site_id' => $site->id, 'program_id' => $program->id], $companyScope);
                    $assessment = $this->record('company_assessments', $companyScope + ['site_id' => $site->id, 'program_id' => $program->id, 'trainer_id' => $trainer->id], [
                        'program_suitable' => true, 'technical_infrastructure' => true, 'qualified_trainer' => true,
                        'ohs_suitable' => true, 'physical_conditions' => true, 'activity_diversity' => true, 'onsite_inspected' => true,
                        'explanations' => ['demo' => 'Sentetik onaylı değerlendirme; gerçek yerinde inceleme değildir.'],
                        'valid_from' => $practiceStart, 'valid_until' => $term->ends_on, 'state' => 'onaylandi',
                    ]);
                    $offer = $this->record('offers', $termScope + ['site_id' => $site->id], [
                        'company_id' => $company->id, 'trainer_id' => $trainer->id, 'protocol_id' => $protocol->id,
                        'assessment_id' => $assessment->id, 'capacity' => 5, 'interview_required' => false, 'state' => 'ilan_edildi',
                        'duties' => 'DEMO — '.$definition['program'].' alanında gözetimli sentetik eğitim görevleri.',
                        'transport_information' => 'DEMO — sentetik şube; ulaşım süresini tercih kaydında beyan edin.',
                    ]);
                    if ($reasons = app(Eligibility::class)->offerReasons($offer)) {
                        throw new \RuntimeException("Demo teklif uygun değil ($tag): ".implode(' ', $reasons));
                    }
                }
            }
            foreach($users as $role=>$u){
                if($role==='ogrenci')continue;
                $data=$scope+['role'=>$role,'user_id'=>$u->id,'valid_from'=>now()->subDay(),'state'=>'aktif'];
                if(in_array($role,['bolum_komisyon','program_baskani','belge_gorevlisi','akademik_danisman']))$data['program_id']=$program->id;
                if(in_array($role,['egitici','isletme_yetkilisi']))$data['company_id']=$company->id;
                Records::create('role_assignments',$data);
            }
            Records::create('adviser_assignments',$studentScope+['user_id'=>$users['akademik_danisman']->id,'valid_from'=>$term->starts_on,'valid_until'=>$term->ends_on,'state'=>'aktif']);
            $this->educationExample($term, $offer, $student, $users, $boardDoc, $practiceStart);
            $this->annexes();
            echo 'Hesaplar '.User::count().' Roller '.Records::query('role_assignments')->count().' Basvurular '.Records::query('applications')->count();
        });
    }
}
