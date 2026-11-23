<?php

namespace Tests\Feature;

use App\Mail\WorkflowMail;
use App\Models\CnaSolicitud;
use App\Models\PromesaPago;
use App\Models\User;
use App\Support\WorkflowMailer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;

class V3MailWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private array $filesToDelete = [];

    protected function tearDown(): void
    {
        foreach ($this->filesToDelete as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_promesa_creation_mails_match_creator_role_workflow(): void
    {
        Mail::fake();

        [$admin, $supervisor, $asesor] = $this->workflowUsers();
        [$dni, $operation] = $this->createClientAccount();

        $this->actingAs($asesor)
            ->post(route('clientes.promesas.store', $dni), $this->promesaPayload($operation, 'Promesa asesor mail'))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $asesorPromesa = PromesaPago::where('nota', 'Promesa asesor mail')->firstOrFail();
        $this->assertSame('pendiente', $asesorPromesa->workflow_estado);
        $this->assertActionMail($supervisor->email, 'Abrir autorización', '/autorizacion', '/clientes/');
        Mail::assertSent(WorkflowMail::class, fn (WorkflowMail $mail) => $mail->hasTo($asesor->email)
            && ($mail->fields['Asesor solicitante'] ?? null) === $asesor->name
            && ($mail->fields['Supervisor a cargo'] ?? null) === $supervisor->name
            && ! array_key_exists('Supervisor solicitante', $mail->fields));

        $this->actingAs($supervisor)
            ->post(route('clientes.promesas.store', $dni), $this->promesaPayload($operation, 'Promesa supervisor mail'))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $supervisorPromesa = PromesaPago::where('nota', 'Promesa supervisor mail')->firstOrFail();
        $this->assertSame('preaprobada', $supervisorPromesa->workflow_estado);
        $this->assertActionMail($admin->email, 'Abrir autorización', '/autorizacion', '/clientes/');
        Mail::assertSent(WorkflowMail::class, fn (WorkflowMail $mail) => $mail->hasTo($supervisor->email)
            && ($mail->fields['Supervisor solicitante'] ?? null) === $supervisor->name
            && ! array_key_exists('Supervisor a cargo', $mail->fields));

        $this->actingAs($admin)
            ->post(route('clientes.promesas.store', $dni), $this->promesaPayload($operation, 'Promesa admin mail'))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $adminPromesa = PromesaPago::where('nota', 'Promesa admin mail')->firstOrFail();
        $this->assertSame('aprobada', $adminPromesa->workflow_estado);
        $this->assertActionMail($admin->email, 'Ver estado', '/clientes/'.$dni, '/autorizacion');
        Mail::assertSent(WorkflowMail::class, fn (WorkflowMail $mail) => $mail->hasTo($admin->email)
            && ($mail->fields['Administrador solicitante'] ?? null) === $admin->name
            && ! array_key_exists('Supervisor a cargo', $mail->fields));
    }

    public function test_cna_creation_mails_match_creator_role_workflow(): void
    {
        Mail::fake();
        $this->forceDocxFallback();
        $this->ensureCnaTemplate();

        [$admin, $supervisor, $asesor] = $this->workflowUsers();
        [$dni, $operation] = $this->createClientAccount();

        $this->actingAs($asesor)
            ->post(route('clientes.cna.store', $dni), $this->cnaPayload($operation, 'CNA asesor mail'))
            ->assertRedirect(route('clientes.show', $dni))
            ->assertSessionHasNoErrors();

        $asesorCna = CnaSolicitud::where('observacion', 'CNA asesor mail')->firstOrFail();
        $this->assertSame('pendiente', $asesorCna->workflow_estado);
        $this->assertActionMail($supervisor->email, 'Abrir autorización', '/autorizacion', '/clientes/');
        Mail::assertSent(WorkflowMail::class, fn (WorkflowMail $mail) => $mail->hasTo($asesor->email)
            && ($mail->fields['Asesor solicitante'] ?? null) === $asesor->name
            && ($mail->fields['Supervisor a cargo'] ?? null) === $supervisor->name
            && ! array_key_exists('Supervisor solicitante', $mail->fields));

        $this->actingAs($supervisor)
            ->post(route('clientes.cna.store', $dni), $this->cnaPayload($operation, 'CNA supervisor mail'))
            ->assertRedirect(route('clientes.show', $dni))
            ->assertSessionHasNoErrors();

        $supervisorCna = CnaSolicitud::where('observacion', 'CNA supervisor mail')->firstOrFail();
        $this->assertSame('preaprobada', $supervisorCna->workflow_estado);
        $this->assertActionMail($admin->email, 'Abrir autorización', '/autorizacion', '/clientes/');
        Mail::assertSent(WorkflowMail::class, fn (WorkflowMail $mail) => $mail->hasTo($supervisor->email)
            && ($mail->fields['Supervisor solicitante'] ?? null) === $supervisor->name
            && ! array_key_exists('Supervisor a cargo', $mail->fields));

        $this->actingAs($admin)
            ->post(route('clientes.cna.store', $dni), $this->cnaPayload($operation, 'CNA admin mail'))
            ->assertRedirect(route('clientes.show', $dni))
            ->assertSessionHasNoErrors();

        $adminCna = CnaSolicitud::where('observacion', 'CNA admin mail')->firstOrFail();
        $this->assertSame('aprobada', $adminCna->workflow_estado);
        $this->assertActionMail($admin->email, 'Ver estado', '/clientes/'.$dni, '/autorizacion');
        Mail::assertSent(WorkflowMail::class, fn (WorkflowMail $mail) => $mail->hasTo($admin->email)
            && ($mail->fields['Administrador solicitante'] ?? null) === $admin->name
            && ! array_key_exists('Supervisor a cargo', $mail->fields));
        $this->filesToDelete[] = storage_path('app/'.$adminCna->docx_path);
    }

    public function test_advisor_preapproval_emails_identify_requester_and_supervisor_for_both_modules(): void
    {
        Mail::fake();

        [$admin, $supervisor, $asesor] = $this->workflowUsers();
        [$dni, $operation] = $this->createClientAccount();

        $this->actingAs($asesor)
            ->post(route('clientes.promesas.store', $dni), $this->promesaPayload($operation, 'Promesa para preaprobar'))
            ->assertSessionHasNoErrors();
        $promesa = PromesaPago::where('nota', 'Promesa para preaprobar')->firstOrFail();

        $this->actingAs($supervisor)
            ->post(route('autorizacion.preaprobar', $promesa), ['nota_estado' => 'Revisión de supervisión'])
            ->assertSessionHasNoErrors();

        Mail::assertSent(WorkflowMail::class, fn (WorkflowMail $mail) => $mail->hasTo($admin->email)
            && $mail->status === 'Preaprobada'
            && ($mail->fields['Asesor solicitante'] ?? null) === $asesor->name
            && ($mail->fields['Supervisor a cargo'] ?? null) === $supervisor->name
            && ($mail->fields['Supervisor que preaprobó'] ?? null) === $supervisor->name);
        Mail::assertSent(WorkflowMail::class, fn (WorkflowMail $mail) => $mail->hasTo($asesor->email)
            && $mail->title === 'Promesa preaprobada');

        $this->actingAs($asesor)
            ->post(route('clientes.cna.store', $dni), $this->cnaPayload($operation, 'CNA para preaprobar'))
            ->assertSessionHasNoErrors();
        $cna = CnaSolicitud::where('observacion', 'CNA para preaprobar')->firstOrFail();

        $this->actingAs($supervisor)
            ->post(route('cna.preaprobar', $cna), ['nota_estado' => 'Revisión CNA'])
            ->assertSessionHasNoErrors();

        Mail::assertSent(WorkflowMail::class, fn (WorkflowMail $mail) => $mail->hasTo($admin->email)
            && $mail->status === 'En espera de aprobación'
            && ($mail->fields['Asesor solicitante'] ?? null) === $asesor->name
            && ($mail->fields['Supervisor a cargo'] ?? null) === $supervisor->name
            && ($mail->fields['Supervisor que preaprobó'] ?? null) === $supervisor->name);
        Mail::assertSent(WorkflowMail::class, fn (WorkflowMail $mail) => $mail->hasTo($asesor->email)
            && $mail->title === 'CNA preaprobada');
    }

    public function test_financobro_advisor_mail_separates_requester_from_assigned_supervisor(): void
    {
        Mail::fake();

        [, $supervisor, $asesor] = $this->workflowUsers();
        [$dni, $operation] = $this->createClientAccount('Cliente Financobro Mail', 'FINANCOBRO');
        $promesa = $this->createPromesa($dni, $operation, $asesor, 'pendiente');
        $cna = $this->createCna($dni, $operation, $asesor, 'pendiente');
        $cna->update(['titular' => 'Cliente Financobro Mail']);

        WorkflowMailer::promesaPendiente($promesa);
        WorkflowMailer::cnaPendiente($cna->fresh());

        foreach (['Promesas', 'CNA'] as $module) {
            Mail::assertSent(WorkflowMail::class, fn (WorkflowMail $mail) => $mail->module === $module
                && ($mail->fields['Cliente'] ?? null) === 'Cliente Financobro Mail'
                && ($mail->fields['Asesor solicitante'] ?? null) === $asesor->name
                && ($mail->fields['Supervisor a cargo'] ?? null) === $supervisor->name
                && ! array_key_exists('Supervisor solicitante', $mail->fields)
                && ! array_key_exists('Supervisor que preaprobó', $mail->fields));
        }
    }

    public function test_advisor_without_assigned_supervisor_does_not_invent_mail_context(): void
    {
        $asesor = $this->makeUser('asesor');
        [$dni, $operation] = $this->createClientAccount();
        $promesa = $this->createPromesa($dni, $operation, $asesor, 'pendiente');
        $cna = $this->createCna($dni, $operation, $asesor, 'pendiente');

        $this->assertArrayNotHasKey('Supervisor a cargo', WorkflowMailer::promesaContext($promesa)['fields']);
        $this->assertArrayNotHasKey('Supervisor a cargo', WorkflowMailer::cnaContext($cna)['fields']);
    }

    public function test_resolution_mails_are_informative_and_point_to_client_status(): void
    {
        Mail::fake();
        $this->forceDocxFallback();
        $this->ensureCnaTemplate();

        [$admin, $supervisor, $asesor] = $this->workflowUsers();
        [$dni, $operation] = $this->createClientAccount();

        $promesa = $this->createPromesa($dni, $operation, $asesor, 'preaprobada', $supervisor);

        $this->actingAs($admin)
            ->post(route('autorizacion.aprobar', $promesa), ['nota_estado' => 'ok admin'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertActionMail($asesor->email, 'Ver estado', '/clientes/'.$dni, '/autorizacion');

        $cna = $this->createCna($dni, $operation, $asesor, 'preaprobada', $supervisor);

        $this->actingAs($admin)
            ->post(route('cna.rechazar.admin', $cna), ['nota_estado' => 'rechazo admin'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertActionMail($asesor->email, 'Ver estado', '/clientes/'.$dni, '/autorizacion');
        Mail::assertSent(WorkflowMail::class, fn (WorkflowMail $mail) => $mail->hasTo($asesor->email)
            && ($mail->fields['Motivo de rechazo'] ?? null) === 'rechazo admin');
    }

    public function test_supervisor_cna_sends_two_creation_messages_and_one_approval_message_without_duplicates(): void
    {
        Mail::fake();
        $this->forceDocxFallback();
        $this->ensureCnaTemplate();

        [$admin, $supervisor] = $this->workflowUsers();
        [$dni, $operation] = $this->createClientAccount();

        $this->actingAs($supervisor)
            ->post(route('clientes.cna.store', $dni), $this->cnaPayload($operation, 'CNA tres comunicaciones'))
            ->assertRedirect(route('clientes.show', $dni))
            ->assertSessionHasNoErrors();

        $cna = CnaSolicitud::where('observacion', 'CNA tres comunicaciones')->firstOrFail();
        $creationMailCount = WorkflowMailer::adminRecipientUsers()->pluck('email')->unique()->count() + 1;
        Mail::assertSent(WorkflowMail::class, $creationMailCount);
        Mail::assertSent(WorkflowMail::class, function (WorkflowMail $mail) use ($admin, $cna, $operation) {
            return $mail->hasTo($admin->email)
                && $mail->status === 'En espera de aprobación'
                && $mail->fields['Nro. carta'] === $cna->nro_carta
                && $mail->fields['Operacion(es)'] === $operation
                && $mail->fields['Monto pagado'] === 'S/ 150.00'
                && $mail->fields['Fecha de pago realizado'] !== '-';
        });
        Mail::assertSent(WorkflowMail::class, fn (WorkflowMail $mail) => $mail->hasTo($supervisor->email)
            && $mail->title === 'CNA registrada correctamente');

        $this->actingAs($admin)
            ->post(route('cna.aprobar', $cna), ['nota_estado' => 'Aprobación controlada'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        Mail::assertSent(WorkflowMail::class, $creationMailCount + 1);
        Mail::assertSent(WorkflowMail::class, fn (WorkflowMail $mail) => $mail->hasTo($supervisor->email)
            && $mail->status === 'Aprobada'
            && str_contains($mail->intro, 'documento CNA ya está disponible'));

        $this->actingAs($admin)
            ->post(route('cna.aprobar', $cna->fresh()), ['nota_estado' => 'Reintento'])
            ->assertRedirect()
            ->assertSessionHasErrors();

        Mail::assertSent(WorkflowMail::class, $creationMailCount + 1);
        $this->filesToDelete[] = storage_path('app/'.$cna->fresh()->docx_path);
    }

    public function test_staging_redirect_routes_every_recipient_to_test_inbox_and_audits_originals(): void
    {
        config([
            'mail.default' => 'array',
            'mail.redirect.enabled' => true,
            'mail.redirect.required' => true,
            'mail.redirect.to' => 'buzon-pruebas@kpinvest.test',
            'mail.redirect.audit_channel' => 'null',
        ]);
        Mail::purge('array');

        $mailer = Mail::mailer('array');
        $transport = $mailer->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $transport->flush();

        $mailer->raw('Prueba de redirección', function ($message) {
            $message->to('empleado-original@kpinvest.pe')
                ->cc('administrador-original@kpinvest.pe')
                ->subject('Prueba segura de staging');
        });

        $sent = $transport->messages()->sole()->getOriginalMessage();
        $this->assertSame(['buzon-pruebas@kpinvest.test'], array_map(
            fn ($address) => $address->getAddress(),
            $sent->getTo(),
        ));
        $this->assertSame([], $sent->getCc());
        $this->assertSame([], $sent->getBcc());
        $this->assertSame(
            'empleado-original@kpinvest.pe, administrador-original@kpinvest.pe',
            $sent->getHeaders()->get('X-KP-Original-To')?->getBodyAsString(),
        );

        $transport->flush();
        config(['mail.redirect.to' => 'casilla-invalida']);

        $mailer->raw('No debe salir', fn ($message) => $message
            ->to('empleado-real@kpinvest.pe')
            ->subject('Bloqueo seguro'));

        $this->assertCount(0, $transport->messages());

        config([
            'mail.redirect.enabled' => false,
            'mail.redirect.required' => true,
            'mail.redirect.to' => 'buzon-pruebas@kpinvest.test',
        ]);

        $mailer->raw('Tampoco debe salir', fn ($message) => $message
            ->to('otro-empleado-real@kpinvest.pe')
            ->subject('Redirección obligatoria deshabilitada'));

        $this->assertCount(0, $transport->messages());
    }

    private function assertActionMail(string $email, string $text, string $urlContains, string $urlNotContains): void
    {
        Mail::assertSent(WorkflowMail::class, function (WorkflowMail $mail) use ($email, $text, $urlContains, $urlNotContains) {
            return $mail->hasTo($email)
                && $mail->actionText === $text
                && str_contains((string) $mail->actionUrl, $urlContains)
                && ! str_contains((string) $mail->actionUrl, $urlNotContains);
        });
    }

    private function workflowUsers(): array
    {
        $admin = $this->makeUser('administrador');
        $supervisor = $this->makeUser('supervisor');
        $asesor = $this->makeUser('asesor', ['supervisor_id' => $supervisor->id]);

        return [$admin, $supervisor, $asesor];
    }

    private function makeUser(string $role, array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => 'V3 Mail '.$role.' '.Str::random(8),
            'email' => 'v3-mail-'.$role.'-'.Str::uuid().'@example.test',
            'password' => Hash::make('secret123'),
            'role' => $role,
            'active' => 1,
        ], $attributes));
    }

    private function createClientAccount(
        string $clientName = 'Cliente Mail Workflow V3',
        string $entity = 'BBVA',
    ): array {
        $dni = 'V3MAIL'.Str::upper(Str::random(8));
        $operation = 'V3MAILOP'.Str::upper(Str::random(8));

        DB::table('clientes_cuentas')->insert([
            'numdoc' => $dni,
            'cuenta' => 'CTA-'.$operation,
            'nombre' => $clientName,
            'dpto' => 'Lima',
            'operacion' => $operation,
            'entidad' => $entity,
            'producto' => 'Producto Mail V3',
            'cosecha' => 'BBVA1',
            'moneda' => 'PEN',
            'fecha_compra' => now()->subYear()->toDateString(),
            'fecha_castigo' => now()->subMonths(6)->toDateString(),
            'deuda_capital' => 1000,
            'interes' => 50,
            'deuda_total' => 1050,
            'direccion' => 'Direccion Mail V3',
            'provincia' => 'Lima',
            'distrito' => 'Lima',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$dni, $operation];
    }

    private function promesaPayload(string $operation, string $note): array
    {
        return [
            'tipo' => 'cancelacion',
            'telefono' => '999111222',
            'operaciones' => [$operation],
            'fecha_pago' => now()->addDays(3)->toDateString(),
            'monto_cancel' => '100.00',
            'nota' => $note,
        ];
    }

    private function cnaPayload(string $operation, string $note): array
    {
        return [
            'titular' => 'Cliente Mail Workflow V3',
            'fecha_pago_realizado' => now()->toDateString(),
            'monto_pagado' => '150.00',
            'operaciones' => [$operation],
            'observacion' => $note,
        ];
    }

    private function createPromesa(
        string $dni,
        string $operation,
        User $owner,
        string $state,
        ?User $supervisor = null
    ): PromesaPago {
        $promesa = PromesaPago::create([
            'dni' => $dni,
            'operacion' => $operation,
            'fecha_promesa' => now()->toDateString(),
            'fecha_pago' => now()->addDays(3)->toDateString(),
            'monto' => 120,
            'workflow_estado' => $state,
            'tipo' => 'cancelacion',
            'telefono' => '999111222',
            'nota' => 'V3 mail workflow',
            'user_id' => $owner->id,
            'pre_aprobado_por' => $supervisor?->id,
            'pre_aprobado_at' => $supervisor ? now() : null,
        ]);

        DB::table('promesa_operaciones')->insert([
            'promesa_id' => $promesa->id,
            'operacion' => $operation,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $promesa;
    }

    private function createCna(
        string $dni,
        string $operation,
        User $owner,
        string $state,
        ?User $supervisor = null
    ): CnaSolicitud {
        return CnaSolicitud::create([
            'correlativo' => random_int(100000, 999999),
            'nro_carta' => 'V3MAIL'.Str::upper(Str::random(8)),
            'fecha_pago_realizado' => now()->toDateString(),
            'monto_pagado' => 150,
            'observacion' => 'CNA mail workflow',
            'dni' => $dni,
            'titular' => 'Cliente Mail Workflow V3',
            'producto' => 'Producto Mail V3',
            'operaciones' => [$operation],
            'workflow_estado' => $state,
            'user_id' => $owner->id,
            'pre_aprobado_por' => $supervisor?->id,
            'pre_aprobado_at' => $supervisor ? now() : null,
        ]);
    }

    private function ensureCnaTemplate(): void
    {
        $dir = storage_path('app/templates');

        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $path = $dir.'/cna_kpinvest.docx';

        if (is_file($path)) {
            return;
        }

        $phpWord = new PhpWord;
        $section = $phpWord->addSection();
        $section->addText('${nro_carta} ${nombre} ${numdoc} ${aprobado_at}');
        $section->addText('${operacion} ${cuenta} ${entidad}');

        IOFactory::createWriter($phpWord, 'Word2007')->save($path);
        $this->filesToDelete[] = $path;
    }

    private function forceDocxFallback(): void
    {
        config([
            'services.ilovepdf.public' => null,
            'services.ilovepdf.secret' => null,
        ]);
    }
}
