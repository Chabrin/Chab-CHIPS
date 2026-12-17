<?php

use App\Http\Controllers\SupportManagementController;
use App\Http\Controllers\TicketController;
use App\Models\Notification;
use App\Models\Ticket;
use App\Models\User;
use App\Services\SupportClock;
use App\Services\TicketSupport;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment(['local', 'testing']) || config('database.default') !== 'pgsql' || config('database.connections.pgsql.host') !== '127.0.0.1') {
    throw new RuntimeException('Run only on a local test installation with seeded support, Director and accountant roles.');
}
function verify($ok, $label)
{
    if (! $ok) {
        throw new Exception($label);
    }echo "PASS $label\n";
}
function upload($u, $data, $files)
{
    auth()->setUser($u);
    $r = Request::create('/tickets', 'POST', $data, [], ['attachments' => $files]);
    app()->instance('request', $r);
}
function fileQA($name, $body)
{
    return UploadedFile::fake()->createWithContent($name, $body);
}
function downloadQA($c, $u, $a, $body)
{
    auth()->setUser($u);
    try {
        $response = $c->downloadAttachment($a->encrypted_id);
    } catch (HttpException $e) {
        verify($body === null && $e->getStatusCode() === 403, 'access denied');

        return;
    }
    ob_start();
    $response->sendContent();
    $bytes = ob_get_clean();
    verify($body === $bytes && str_contains($response->headers->get('Content-Disposition'), $a->original_name), 'download '.$a->original_name);
}
DB::beginTransaction();

$root = storage_path('framework/testing/attachments-'.bin2hex(random_bytes(6)));
config(['support.email' => false, 'filesystems.disks.local.root' => $root]);
Storage::forgetDisk('local');
try {
    $c = new TicketController;
    $html = view('tickets.upload')->render();
    verify(str_contains($html, 'MB each'), 'effective upload limits');
    foreach (TicketSupport::TEAM as $role) {
        echo $role.' '.TicketSupport::team([$role])->count()."\n";
    }
    $lead = TicketSupport::team(['support_lead'])->firstOrFail();
    $user = TicketSupport::team(['directors'])->firstOrFail();
    $other = TicketSupport::team(['accountant'])->firstOrFail();
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
    view()->share('errors', new ViewErrorBag);
    $pdf = "%PDF-1.4\n%test\n%%EOF";
    $data = ['subject' => 'QA '.uniqid(), 'module' => 'Accounting', 'category' => 'System bug', 'priority' => 'medium', 'description' => 'Attachment QA'];
    upload($user, $data, [fileQA('screenshot.png', $png), fileQA('report.pdf', $pdf)]);
    $c->store();
    $t = Ticket::where('subject', $data['subject'])->firstOrFail();
    verify($t->attachments()->count() === 2, 'multiple attachments');
    $id = $t->encrypted_id;
    $a = $t->attachments()->where('original_name', 'screenshot.png')->firstOrFail();
    downloadQA($c, $lead, $a, $png);
    downloadQA($c, $user, $t->attachments()->where('original_name', 'report.pdf')->firstOrFail(), $pdf);
    downloadQA($c, $other, $a, null);
    upload($lead, [], []);
    verify(str_contains($c->adminIndex()->render(), 'Assign to me'), 'queue claim action');
    upload($lead, ['assigned_to' => $lead->id, 'priority' => 'medium', 'claim' => 1], []);
    $c->adminAssign($id);
    verify(str_contains($c->adminShow($id)->render(), 'Confirm resolution'), 'direct resolution action');
    verify($t->fresh()->stage === 'In progress', 'claim starts work');
    $count = $t->replies()->count();
    foreach (['Pending', 'In progress'] as $status) {
        upload($lead, ['stage' => $status], []);
        $response = $c->adminUpdateStatus($id);
        verify($response->getStatusCode() === 303 && str_ends_with($response->getTargetUrl(), '#ticket-result')
            && session('ticket_result.message') === 'Status updated to '.$status.'.', 'status redirect '.$status);
        verify($t->fresh()->display_stage === $status && $t->replies()->count() === $count, 'status without reply '.$status);
    }
    foreach ([[$user, 0, 'client'], [$lead, 0, 'public'], [$lead, 1, 'internal']] as [$actor,$internal,$name]) {
        upload($actor, ['body' => $name, 'internal' => $internal], [fileQA($name.'.txt', $name)]);
        $actor === $lead ? $c->adminReply($id) : $c->reply($id);
        $a = $t->attachments()->where('original_name', $name.'.txt')->firstOrFail();
        downloadQA($c, $lead, $a, $name);
        downloadQA($c, $user, $a, $internal ? null : $name);
    }
    verify(! $c->show($id)->getData()['t']->replies->contains('is_internal_note', true), 'private note hidden');
    foreach (['too many' => array_map(fn ($n) => fileQA("$n.txt", 'text'), range(1, 6)), 'oversize' => [fileQA('big.txt', str_repeat('a', 5242881))], 'invalid type' => [fileQA('test.html', '<html><body>example</body></html>')]] as $test => $files) {
        upload($user, $data, $files);
        try {
            $c->store();
            throw new Exception("accepted $test");
        } catch (ValidationException $e) {
            verify(str_contains(array_key_first($e->errors()), 'attachments'), $test);
        }
    }

    auth()->setUser($lead);
    $m = new SupportManagementController;
    $clock = SupportClock::class;
    $cfg = $clock::DEFAULTS;
    upload($lead, $cfg, []);
    $m->save();
    verify($clock::settings() === $cfg, 'settings');
    verify($clock::add('2026-12-18 16:45', 30, $cfg)->format('Y-m-d H:i') === '2026-12-21 08:15', 'weekend');
    verify($clock::elapsed('2026-12-18 16:45', '2026-12-21 08:15', $cfg) === 30, 'pause');
    verify(str_contains($m->settings()->render(), 'Support team'), 'team');
    $pass = Str::random(24).'!4';
    $email = uniqid().'@example.invalid';
    upload($lead, ['name' => 'QA Support', 'email' => $email, 'password' => $pass, 'password_confirmation' => $pass], []);
    $m->create();
    $member = User::where('email', $email)->firstOrFail();
    verify($member->hasRole('support_lead') && $member->requireReset, 'new administrator');
    foreach ([1, 0] as $block) {
        upload($lead, ['block' => $block], []);
        $m->toggle($member->id);
        verify($member->fresh()->block === (bool) $block, 'toggle '.$block);
    }
    upload($user, [], []);
    try {
        $m->reports();
        throw new Exception('no guard');
    } catch (HttpException $e) {
        verify($e->getStatusCode() === 403, 'guard');
    }
    upload($lead, [], []);
    $t->refresh();
    $t->response_due = now()->addMinutes(10);
    $t->answered_at = null;
    $t->resolution_due = now()->subMinute();
    $t->save();
    $count = fn () => Notification::where('title', 'like', $t->ticket_number.'%')->where('notifiable_id', $lead->id)->count();
    $before = $count();
    $clock::scan();
    $clock::scan();
    verify($count() === $before + 2 && $t->fresh()->response_warning && $t->fresh()->resolution_escalated, 'two distinct alerts without repeats');
    verify(str_contains($m->reports()->render(), 'Monthly trends'), 'reports');
    foreach (['pdf' => '%PDF', 'xlsx' => 'PK'] as $format => $prefix) {
        upload($lead, ['format' => $format], []);
        $r = $m->reports();
        ob_start();
        $r->sendContent();
        $content = ob_get_clean();
        verify(str_starts_with($content, $prefix), $format);
    }

    upload($lead, ['start' => 18] + $cfg, []);
    try {
        $m->save();
        throw new Exception('invalid hours accepted');
    } catch (ValidationException $e) {
        verify(isset($e->errors()['end']), 'invalid hours rejected');
    }
    upload($lead, ['from' => '2026-02-02', 'to' => '2026-02-01'], []);
    try {
        $m->reports();
        throw new Exception('bad dates accepted');
    } catch (ValidationException $e) {
        verify(isset($e->errors()['to']), 'reversed dates rejected');
    }
    upload($lead, ['from' => '1901-01-01', 'to' => '1901-01-02'], []);
    verify($m->reports()->getData()['summary']['Received'] === 0, 'empty period');
    // Reuse only the transaction-local test account, with no lead privileges.
    $member->roles()->sync([App\Models\Role::where('name', 'support_developer')->firstOrFail()->id]);
    $developer = $member->fresh();
    upload($developer, [], []);
    verify($c->adminIndex()->render() !== '', 'developer queue');
    verify($c->adminShow($id)->render() !== '', 'developer detail');
    foreach (['settings', 'reports', 'create', 'save'] as $action) {
        try {
            $m->$action();
            throw new Exception("Developer allowed to use $action");
        } catch (HttpException $e) {
            verify($e->getStatusCode() === 403, "developer denied $action");
        }
    }
    upload($lead, ['assigned_to' => $developer->id, 'priority' => 'urgent'], []);
    $c->adminAssign($id);
    verify($t->fresh()->assigned_to === $developer->id, 'developer assignment');
    foreach (['Awaiting information', 'Resolved'] as $stage) {
        upload($developer, ['stage' => $stage, 'body' => 'QA reply'], []);
        $response = $c->adminReply($id);
        if ($stage === 'Resolved') {
            verify($response->getStatusCode() === 303 && str_contains($c->adminShow($id)->render(), 'Ticket resolved.'), 'resolution redirect and banner');
        }
        verify($t->fresh()->stage === $stage, $stage);
        if ($stage === 'Awaiting information') {
            verify((bool) $t->fresh()->paused_at, 'timer paused');
            upload($user, ['body' => 'Requested information'], []);
            $c->reply($id);
            verify(! $t->fresh()->paused_at, 'timer resumed');
        }
    }
    upload($user, [], []);
    verify(str_contains($c->show($id)->render(), 'Confirm fix and close'), 'confirmation form');
    upload($user, ['confirm' => 1], [fileQA('unexpected.txt', 'test')]);
    try {
        $c->reply($id);
        throw new Exception('attachment accepted on closure');
    } catch (ValidationException $e) {
        verify(isset($e->errors()['attachments']), 'separate confirmation');
    }
    upload($user, ['body' => 'Still happening'], []);
    $c->reply($id);
    verify($t->fresh()->stage === 'Reopened' && $t->fresh()->resolution_start, 'new deadline on reopening');
    foreach (['Resolved'] as $stage) {
        upload($lead, ['stage' => $stage, 'body' => 'QA resolution'], []);
        $c->adminReply($id);
    }
    upload($user, ['confirm' => 1], []);
    $c->reply($id);
    verify($t->fresh()->isClosed(),'confirmed closure');

} catch (Throwable $e) {
    echo get_class($e).' '.$e->getMessage().' '.$e->getFile().':'.$e->getLine();
    $failed = true;
} finally {
    DB::rollBack();
    (new Filesystem)->deleteDirectory($root);
}
exit(isset($failed) ? 1 : 0);
