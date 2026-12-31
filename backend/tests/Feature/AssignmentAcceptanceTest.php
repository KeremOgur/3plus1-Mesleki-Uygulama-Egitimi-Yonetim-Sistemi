<?php
namespace Tests\Feature;
use Tests\TestCase;
use Tests\Support\Fixture as F;
use App\Domain\{Records,Matching,Eligibility,Education,EducationModel,DomainError};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\{DB,Queue,Storage};
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
class AssignmentAcceptanceTest extends TestCase
{
 use DatabaseTransactions;
 private function login(array $g,string $role='ogrenci',array $scope=[]): void {
  Sanctum::actingAs($g['u']);
  $a=$role==='ogrenci'?$g['role']:F::make('role_assignments',$scope+['institution_id'=>$g['institution']->id,'user_id'=>$g['u']->id,'program_id'=>in_array($role,['bolum_komisyon','program_baskani'])?$g['prog']->id:null,'company_id'=>in_array($role,['isletme_yetkilisi','egitici'])?$g['company']->id:null,'role'=>$role,'valid_from'=>now()->subDay(),'state'=>'aktif']);
  $this->withHeaders(['X-Assignment-Id'=>$a->id,'Idempotency-Key'=>(string)\Illuminate\Support\Str::uuid()]);
 }
 private function policy(array $g,array $extra=[]){return F::make('matching_policies',$extra+['institution_id'=>$g['institution']->id,'program_id'=>$g['prog']->id,'term_id'=>$g['term']->id,'revision'=>1,'preference_weight'=>.75,'transport_weight'=>.25,'max_preferences'=>10,'transport_rules'=>[['max_minutes'=>30,'score'=>100],['score'=>20]],'seed'=>'source-audit','time_limit_seconds'=>10,'decision_document_id'=>$g['doc']->id,'state'=>'onaylandi']);}
 private function placement(array $g,array $extra=[]){return F::make('placements',$extra+['company_id'=>$g['company']->id]+Records::scope($g['app'])+['application_id'=>$g['app']->id,'offer_id'=>$g['offer']->id,'starts_on'=>$g['term']->starts_on,'ends_on'=>$g['term']->ends_on,'state'=>'ilan_edildi']);}

 public function test_pdf_isg_and_expiry() {
  $g=F::graph(); $policy=$this->policy($g); $matcher=app(Matching::class);
  $this->assertTrue($matcher->snapshot($policy)['candidates'][0]['eligible']);
  $g['assessment']->ohs_suitable=false;$g['assessment']->save();
  $this->assertFalse($matcher->snapshot($policy)['candidates'][0]['eligible']);
  $g['assessment']->ohs_suitable=true;$g['assessment']->save();
  $g['protocol']->valid_until='2026-09-30';$g['protocol']->save();
  $this->assertFalse($matcher->snapshot($policy)['candidates'][0]['eligible']);
 }
 public function test_pdf_deadline_and_replay() {
  $g=F::graph();$this->policy($g);$this->login($g);
  $path='/api/v1/applications/'.$g['app']->id;
  $deadline=\Carbon\Carbon::parse($g['term']->preference_deadline);
  $this->travelTo($deadline->copy()->subSecond());
  $data=['preferences'=>[['offer_id'=>$g['offer']->id,'reachable'=>true,'one_way_minutes'=>20]],'version'=>$g['app']->version];
  $draft=$this->putJson($path.'/preferences',$data)->assertOk()->json();
  $body=['version'=>$draft['application_version'],'revision'=>$draft['revision']];
  $response=$this->postJson($path.'/submit-preferences',$body)->assertOk();
  $this->postJson($path.'/submit-preferences',$body)->assertOk()->assertHeader('Idempotent-Replayed','true')->assertExactJson($response->json());
  $this->assertSame(1,Records::query('preferences')->where('application_id',$g['app']->id)->where('revision',$draft['revision'])->whereNotNull('submitted_at')->count());
  $this->withHeader('Idempotency-Key',(string)\Illuminate\Support\Str::uuid());
  $data['version']=$g['app']->refresh()->version;
  $draft=$this->putJson($path.'/preferences',$data)->assertOk()->json();
  $this->travelTo($deadline->copy()->addSecond());
  $this->postJson($path.'/submit-preferences',['version'=>$draft['application_version'],'revision'=>$draft['revision']])->assertStatus(409);
  $this->assertFalse(Records::query('preferences')->where('application_id',$g['app']->id)->where('revision',$draft['revision'])->whereNotNull('submitted_at')->exists());
  $this->travelBack();
 }
 public function test_pdf_interview_rejection(){
  $g=F::graph();$this->login($g,'isletme_yetkilisi');
  $body=['application_id'=>$g['app']->id,'offer_id'=>$g['offer']->id,'scheduled_at'=>now()->toISOString(),'result'=>'ret'];
  $response=$this->postJson('/api/v1/resources/interviews',$body)->assertStatus(422);
  $this->assertArrayHasKey('reason',$response->json('field_errors'));
  $this->withHeader('Idempotency-Key',(string)\Illuminate\Support\Str::uuid());
  $this->postJson('/api/v1/resources/interviews',$body+['reason'=>'İş kapsamı uyuşmuyor','reason_code'=>'uyumsuz'])->assertCreated();
  $this->assertFalse(app(Eligibility::class)->pair($g['app'],$g['offer'])['eligible']);
 }
 public function test_pdf_foreign_student_file() {
  $g=F::graph();$this->login($g);
  $other=F::make('students',['institution_id'=>$g['institution']->id,'program_id'=>$g['prog']->id,'user_id'=>\App\Models\User::factory()->create()->id,'student_no'=>'OTHER','gpa_scale'=>4]);
  $doc=F::make('documents',Records::scope($other)+['target_type'=>'students','target_id'=>$other->id,'classification'=>'kurum_ici','scan_status'=>'temiz','object_key'=>'foreign.txt']);
  $this->getJson('/api/v1/resources/documents/'.$doc->id)->assertForbidden();
  $this->getJson('/api/v1/documents/'.$doc->id.'/download')->assertForbidden();
 }
 public function test_pdf_unauthorized_final_and_word_review(){
  $g=F::graph(); $this->login($g,'bolum_komisyon');
  $p=$this->placement($g,['state'=>'onerildi']);
    $site=F::make('company_sites',Records::scope($g['site'])+['name'=>'İkinci şube','capacity_type'=>'ortak','total_capacity'=>2,'hazard_class'=>'az_tehlikeli']);
  $trainer=F::make('trainer_qualifications',['site_id'=>$site->id]+Records::scope($g['trainer'])+$g['trainer']->only(array_keys(config('domain.trainer_qualifications.fields')))+['state'=>'onaylandi']);
  $assessment=F::make('company_assessments',['site_id'=>$site->id,'trainer_id'=>$trainer->id]+Records::scope($g['assessment'])+$g['assessment']->only(array_keys(config('domain.company_assessments.fields')))+['state'=>'onaylandi']);
  F::make('protocol_scopes',Records::scope($g['assessment'])+['site_id'=>$site->id,'protocol_id'=>$g['protocol']->id]);
  $other=F::make('offers',['site_id'=>$site->id,'trainer_id'=>$trainer->id,'assessment_id'=>$assessment->id]+Records::scope($g['offer'])+$g['offer']->only(array_keys(config('domain.offers.fields')))+['state'=>'ilan_edildi']);

  $this->assertFalse(app(Eligibility::class)->pair($g['app'],$other)['eligible']);
  F::make('preferences',Records::scope($g['pref'])+['application_id'=>$g['app']->id,'offer_id'=>$other->id,'revision'=>1,'rank'=>2,'one_way_minutes'=>20,'reachable'=>true,'transport_verified'=>true,'submitted_at'=>now()]);
  $this->postJson('/api/v1/placements/'.$p->id.'/review',['version'=>$p->version,'offer_id'=>$other->id,'reason'=>'Daha uygun ulaşım'])->assertOk();
  $this->assertSame($other->id,$p->refresh()->offer_id);
  $this->assertSame('Daha uygun ulaşım',$p->reason);
  $this->assertTrue(DB::table('audit_events')->where('target_id',$p->id)->where('actor_id',$g['u']->id)->whereNotNull('occurred_at')->whereNotNull('reason')->exists());
  $this->postJson('/api/v1/resources/placements/'.$p->id.'/transition',['version'=>$p->version,'state'=>'onaylandi'])->assertForbidden();
 }
 public function test_pdf_grade_isg_59():void

    {
        $g=F::graph();$p=F::make('placements',Records::scope($g['app'])+['company_id'=>$g['company']->id,'application_id'=>$g['app']->id,'offer_id'=>$g['offer']->id,'starts_on'=>'2026-10-01','ends_on'=>'2027-01-14']);
        for($i=0;$i<75;$i++)F::make('attendance',Records::scope($p)+['date'=>\Carbon\Carbon::parse($p->starts_on)->addDays($i)->toDateString(),'planned_minutes'=>480,'attended_minutes'=>480,'shift_type'=>'gunduz','mark'=>'V','state'=>'onaylandi']);
        $catalog=['institution_id'=>$g['institution']->id,'program_id'=>$g['prog']->id];
        $output=F::make('program_outputs',$catalog+['board_document_id'=>$g['doc']->id]);
        $outcome=F::make('learning_outcomes',$catalog+['program_output_id'=>$output->id]);
        $rubric=F::make('rubric_versions',$catalog+['board_document_id'=>$g['doc']->id,'state'=>'onaylandi']);
        foreach(['is_yeri'=>60,'danisman'=>80,'dosya_portfolyo'=>60,'sunum'=>100] as $source=>$value)foreach(['mesleki','problem','takim','etik','isg','belgeleme'] as $area)F::make('rubric_evaluations',Records::scope($p)+['rubric_id'=>$rubric->id,'outcome_id'=>$outcome->id,'source'=>$source,'area'=>$area,'score'=>$area==='isg'?59:90,'evidence_document_id'=>$g['doc']->id,'revision'=>1,'state'=>'onaylandi']);
        F::make('training_file_deliveries',Records::scope($p)+['paper_delivered_on'=>$p->ends_on,'electronic_delivered_on'=>$p->ends_on,'electronic_document_id'=>$g['doc']->id,'trainer_approval_document_id'=>$g['doc']->id,'state'=>'onaylandi']);
        F::make('presentations',Records::scope($p)+['document_id'=>$g['doc']->id,'commission_member_id'=>$g['u']->id,'state'=>'onaylandi']);
        $result=app(Education::class)->calculate($p);

  $this->assertEquals(86.9,$result->total_score);
  $this->assertEquals(5.9,$result->area_scores['isg']);
  $this->assertSame('basarisiz',$result->outcome);
 }
 public function test_word_absence_notified(){
  Queue::fake();$g=F::graph();$p=$this->placement($g);
  for($i=0;$i<75;$i++) F::make('attendance',Records::scope($p)+['date'=>\Carbon\Carbon::parse($p->starts_on)->addDays($i)->toDateString(),'planned_minutes'=>480,'attended_minutes'=>$i<15?0:($i===15?420:480),'shift_type'=>'gunduz','mark'=>$i<15?'Y':'V','state'=>'onaylandi']);
  app(\App\Domain\Maintenance::class)->run();
  $this->assertSame(1,Records::query('outbox_events')->where('aggregate_id',$p->id)->where('event_type','like','hatirlatma:devamsizlik:%')->count());
  app(\App\Domain\Outbox::class)->deliver();
  $this->assertTrue(Records::query('notifications')->where('recipient_id',$g['u']->id)->where('message','like','%20%')->exists());
 }
 public function test_word_performance_and_export(){
  $g=F::graph();$this->login($g,'mudur');$p=$this->placement($g);
  foreach(['2025'=>70,'2026'=>90] as $year=>$score)F::make('company_performance',Records::scope($g['company'])+['site_id'=>$g['site']->id,'academic_year'=>(string)$year,'total_score'=>$score,'criterion_scores'=>array_fill(0,8,5),'state'=>'onaylandi']);
  $this->getJson('/api/v1/reports/company-history?company_id='.$g['company']->id)->assertOk()->assertJsonPath('company_performance.total',2);
  $filter=http_build_query($p->only(['company_id','program_id','term_id']));
  $csv=$this->get('/api/v1/exports/placements?format=csv&'.$filter)->assertOk()->streamedContent();
  $this->assertStringContainsString($p->id,$csv);
  foreach(['company_id','program_id','term_id'] as $key){
   $wrong=str_replace($p->$key,(string)\Illuminate\Support\Str::uuid(),$filter);
   $this->assertStringNotContainsString($p->id,$this->get('/api/v1/exports/placements?format=csv&'.$wrong)->assertOk()->streamedContent());
  }
 }
 public function test_word_revision(){
  $g=F::graph();$p=$this->placement($g);
  $this->login($g,'akademik_danisman');
  F::make('adviser_assignments',Records::scope($g['app'])+['user_id'=>$g['u']->id,'valid_from'=>today()->subDay(),'valid_until'=>today()->addDay(),'state'=>'aktif']);
  $r=F::make('weekly_reports',Records::scope($p)+['week_no'=>1,'revision'=>1,'week_start'=>$p->starts_on,'week_end'=>$p->starts_on,'state'=>'egitici_onayi']);
  $this->postJson('/api/v1/resources/weekly_reports/'.$r->id.'/transition',['version'=>$r->version,'state'=>'iade','reason'=>'Kanıt ekleyin'])->assertOk();
  $this->login($g);
  $this->postJson('/api/v1/resources/weekly_reports',['placement_id'=>$p->id,'week_no'=>1,'revision'=>2,'week_start'=>$p->starts_on,'week_end'=>$p->starts_on,'unit'=>'BT','activity_text'=>'Test','knowledge_skills'=>'Test','problems_solutions'=>'Kanıt eklendi'])->assertCreated();
  $this->assertSame('iade',$r->refresh()->state);
  $this->assertSame('Kanıt ekleyin',$r->adviser_review);
  $this->assertSame(2,Records::query('weekly_reports')->where('placement_id',$p->id)->count());
 }

 public function test_word_two_seats_three_students() {
  $g=F::graph();$g['offer']->capacity=2;$g['offer']->save();
  $this->placement($g);
  foreach([2,3] as $n){
   $student=F::make('students',['institution_id'=>$g['institution']->id,'program_id'=>$g['prog']->id,'user_id'=>\App\Models\User::factory()->create()->id,'student_no'=>'QA-'.$n,'gpa_scale'=>4]);
   $app=F::make('applications',['student_id'=>$student->id]+Records::scope($g['app']));
   try{DB::transaction(fn()=>$this->placement($g,['student_id'=>$student->id,'application_id'=>$app->id]));$this->assertSame(2,$n);}
   catch(\Illuminate\Database\QueryException $e){$this->assertSame(3,$n);$this->assertSame('P0001',$e->getCode());}
  }
  $this->assertSame(2,Records::query('placements')->where('offer_id',$g['offer']->id)->count());
 }
 public function test_word_same_school_adviser_and_company_scope(){
  $g=F::graph();$p=$this->placement($g);
  $other=F::make('students',['institution_id'=>$g['institution']->id,'program_id'=>$g['prog']->id,'user_id'=>\App\Models\User::factory()->create()->id,'student_no'=>'OTHER','gpa_scale'=>4]);
  $company=F::make('companies',['institution_id'=>$g['institution']->id,'tax_no'=>'ALT','organization_type'=>'ozel','state'=>'aktif']);
  $app=F::make('applications',['student_id'=>$other->id]+Records::scope($g['app']));
  $otherPlacement=$this->placement($g,['student_id'=>$other->id,'application_id'=>$app->id,'company_id'=>$company->id,'state'=>'onerildi']);
  $own=F::make('attendance',Records::scope($p)+['date'=>$p->starts_on,'mark'=>'V','shift_type'=>'gunduz']);
  $foreign=F::make('attendance',Records::scope($otherPlacement)+['date'=>$p->starts_on,'mark'=>'V','shift_type'=>'gunduz']);
  $cat=['institution_id'=>$g['institution']->id,'program_id'=>$g['prog']->id];
  $out=F::make('program_outputs',$cat+['board_document_id'=>$g['doc']->id]);
  $outcome=F::make('learning_outcomes',$cat+['program_output_id'=>$out->id]);
  $rubric=F::make('rubric_versions',$cat+['board_document_id'=>$g['doc']->id]);
  $eval=['rubric_id'=>$rubric->id,'outcome_id'=>$outcome->id,'source'=>'is_yeri','area'=>'isg','score'=>80,'evidence_document_id'=>$g['doc']->id,'revision'=>1,'state'=>'onaylandi'];
  $ownGrade=F::make('rubric_evaluations',Records::scope($p)+$eval);
  $otherGrade=F::make('rubric_evaluations',Records::scope($otherPlacement)+$eval);
  F::make('adviser_assignments',Records::scope($g['app'])+['user_id'=>$g['u']->id,'valid_from'=>today()->subDay(),'valid_until'=>today()->addDay(),'state'=>'aktif']);
  foreach(['akademik_danisman','isletme_yetkilisi'] as $role){
   $this->login($g,$role);
   foreach([$own,$ownGrade] as $r)$this->getJson('/api/v1/resources/'.$r->getTable().'/'.$r->id)->assertOk();
   foreach([$foreign,$otherGrade] as $r)$this->getJson('/api/v1/resources/'.$r->getTable().'/'.$r->id)->assertForbidden();
  }
 }
 public function test_pdf_revision_preserves_prior_publication(){
  $g=F::graph();$p=$this->placement($g);$this->login($g,'mudur');
  foreach([1=>75,2=>85] as $rev=>$score){
   $result=F::make('success_results',Records::scope($p)+['revision'=>$rev,'total_score'=>$score,'outcome'=>'basarili','state'=>'onaylandi']);
   $this->withHeader('Idempotency-Key',(string)\Illuminate\Support\Str::uuid());
   $this->postJson('/api/v1/publications',['term_id'=>$p->term_id,'targets'=>[['type'=>'success_results','id'=>$result->id]],'decision_document_id'=>$g['doc']->id])->assertCreated()->assertJsonPath('revision',$rev);
  }
  $items=Records::query('publication_items')->where('term_id',$p->term_id)->orderBy('id')->get();
  $this->assertCount(2,$items);$this->assertEquals(75,$items[0]->content['total_score']);$this->assertEquals(85,$items[1]->content['total_score']);
 }

 public function test_alternative_offer_program_and_ranking(){
  $g=F::graph();
    $site=F::make('company_sites',Records::scope($g['site'])+['name'=>'İkinci şube','capacity_type'=>'ortak','total_capacity'=>2,'hazard_class'=>'az_tehlikeli']);
  $trainer=F::make('trainer_qualifications',['site_id'=>$site->id]+Records::scope($g['trainer'])+$g['trainer']->only(array_keys(config('domain.trainer_qualifications.fields')))+['state'=>'onaylandi']);
  $assessment=F::make('company_assessments',['site_id'=>$site->id,'trainer_id'=>$trainer->id]+Records::scope($g['assessment'])+$g['assessment']->only(array_keys(config('domain.company_assessments.fields')))+['state'=>'onaylandi']);
  F::make('protocol_scopes',Records::scope($g['assessment'])+['site_id'=>$site->id,'protocol_id'=>$g['protocol']->id]);
  $other=F::make('offers',['site_id'=>$site->id,'trainer_id'=>$trainer->id,'assessment_id'=>$assessment->id]+Records::scope($g['offer'])+$g['offer']->only(array_keys(config('domain.offers.fields')))+['state'=>'ilan_edildi']);

  $this->assertFalse(app(Eligibility::class)->pair($g['app'],$other)['eligible']);
  F::make('preferences',Records::scope($g['pref'])+['application_id'=>$g['app']->id,'offer_id'=>$other->id,'revision'=>1,'rank'=>2,'one_way_minutes'=>20,'reachable'=>true,'transport_verified'=>true,'submitted_at'=>now()]);

  $matcher=app(Matching::class);$policy=$this->policy($g);
  $snapshot=$matcher->snapshot($policy);
  $pairs=collect($snapshot['candidates'])->keyBy('offer_id');
  $this->assertEquals(100,$pairs[$g['offer']->id]['score']);
  $this->assertEquals(92.5,$pairs[$other->id]['score']);
  $other->program_id=F::make('programs',['institution_id'=>$g['institution']->id,'department_id'=>$g['dept']->id,'code'=>'ALT','name'=>'Program B'])->id;
  $other->save();
  $this->assertNotContains($other->id,array_column($matcher->snapshot($policy)['offers'],'id'));
 }
 public function test_placement_change_after_publication(){
  $g=F::graph();
    $site=F::make('company_sites',Records::scope($g['site'])+['name'=>'İkinci şube','capacity_type'=>'ortak','total_capacity'=>2,'hazard_class'=>'az_tehlikeli']);
  $trainer=F::make('trainer_qualifications',['site_id'=>$site->id]+Records::scope($g['trainer'])+$g['trainer']->only(array_keys(config('domain.trainer_qualifications.fields')))+['state'=>'onaylandi']);
  $assessment=F::make('company_assessments',['site_id'=>$site->id,'trainer_id'=>$trainer->id]+Records::scope($g['assessment'])+$g['assessment']->only(array_keys(config('domain.company_assessments.fields')))+['state'=>'onaylandi']);
  F::make('protocol_scopes',Records::scope($g['assessment'])+['site_id'=>$site->id,'protocol_id'=>$g['protocol']->id]);
  $other=F::make('offers',['site_id'=>$site->id,'trainer_id'=>$trainer->id,'assessment_id'=>$assessment->id]+Records::scope($g['offer'])+$g['offer']->only(array_keys(config('domain.offers.fields')))+['state'=>'ilan_edildi']);

  $this->assertFalse(app(Eligibility::class)->pair($g['app'],$other)['eligible']);
  F::make('preferences',Records::scope($g['pref'])+['application_id'=>$g['app']->id,'offer_id'=>$other->id,'revision'=>1,'rank'=>2,'one_way_minutes'=>20,'reachable'=>true,'transport_verified'=>true,'submitted_at'=>now()]);

  $p=$this->placement($g,['state'=>'bolum_incelemesi']);
  $decision=['decision_no'=>'QA-V1','decision_on'=>today()->toDateString(),'document_id'=>$g['doc']->id,'reason'=>'İlk karar','meeting_date'=>today()->toDateString(),'members_count'=>3,'attendees_count'=>3,'votes_for'=>3,'votes_against'=>0,'chair_vote_for'=>true,'outcome'=>'onay'];
  $this->login($g,'mue_komisyon');
  $this->postJson('/api/v1/resources/placements/'.$p->id.'/transition',['version'=>$p->version,'state'=>'onaylandi']+$decision)->assertOk();
  $this->login($g,'mudur');
  $publish=['term_id'=>$p->term_id,'targets'=>[['type'=>'placements','id'=>$p->id]],'decision_document_id'=>$g['doc']->id];
  $this->postJson('/api/v1/publications',$publish)->assertCreated()->assertJsonPath('revision',1);
  $this->login($g,'bolum_komisyon');
  $this->postJson('/api/v1/placements/'.$p->id.'/review',['version'=>$p->refresh()->version,'offer_id'=>$other->id,'reason'=>'Düzeltme'])->assertStatus(409);
  $this->assertSame('ilan_edildi',$p->refresh()->state);
  $first=Records::query('publication_items')->where('target_id',$p->id)->sole();
  $this->assertSame($g['offer']->id,$first->content['offer_id']);
  try {DB::transaction(fn()=>DB::table('placements')->where('id',$p->id)->delete());$this->fail('silindi');}
  catch(\Illuminate\Database\QueryException $e){$this->assertSame('P0001',$e->getCode());}
 }
 public function test_demo_scope(){
  $this->app['env']='presentation';
  $guard=new \App\Http\Middleware\PresentationScope();
  foreach(['appeals','resources/company_performance','resources/change_requests','resources/annual_reports','resources/incidents','resources/feedback','resources/online_records','resources/nonconformities','resources/payroll','resources/fund_contributions','resources/financial_policies','resources/improvement_actions'] as $path){
   $this->assertSame('OK',$guard->handle(\Illuminate\Http\Request::create('/portal-api/v1/'.$path,'POST'),fn()=>'OK'));
  }
  foreach(['documents','accounts','resources/role_assignments'] as $path){
   try{$guard->handle(\Illuminate\Http\Request::create('/portal-api/v1/'.$path,'POST'),fn()=>response('OK'));$this->fail($path);}
   catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$this->assertSame(403,$e->getStatusCode());}
  }
 }

 public function test_stale_final_approval(){
  $g=F::graph();$policy=$this->policy($g);$matcher=app(Matching::class);
  $snapshot=$matcher->snapshot($policy);
  $run=F::make('matching_runs',Records::scope($policy)+['policy_id'=>$policy->id,'snapshot'=>$snapshot,'snapshot_hash'=>$matcher->hash($snapshot),'algorithm_version'=>$snapshot['algorithm_version'],'state'=>'tamamlandi']);
  $p=$this->placement($g,['state'=>'bolum_incelemesi','run_id'=>$run->id]);
  $g['offer']->capacity=2;$g['offer']->save();
  $this->login($g,'mue_komisyon');
  $decision=['decision_no'=>'QA-STALE','decision_on'=>today()->toDateString(),'document_id'=>$g['doc']->id,'reason'=>'İlk karar','meeting_date'=>today()->toDateString(),'members_count'=>3,'attendees_count'=>3,'votes_for'=>3,'votes_against'=>0,'chair_vote_for'=>true,'outcome'=>'onay'];
  $this->postJson('/api/v1/resources/placements/'.$p->id.'/transition',['version'=>$p->version,'state'=>'onaylandi']+$decision)->assertStatus(409)->assertJsonPath('code','STALE_VERSION');
  $this->assertSame('bolum_incelemesi',$p->refresh()->state);
  $this->assertFalse(Records::query('decisions')->where('target_id',$p->id)->exists());
 }
}
