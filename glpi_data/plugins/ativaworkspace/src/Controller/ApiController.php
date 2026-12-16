<?php

declare(strict_types=1);

namespace GlpiPlugin\Ativaworkspace\Controller;

use Glpi\Controller\AbstractController;
use GlpiPlugin\Ativaworkspace\Application;
use GlpiPlugin\Ativaworkspace\EntraStep;
use GlpiPlugin\Ativaworkspace\Event;
use GlpiPlugin\Ativaworkspace\InstallerStorage;
use GlpiPlugin\Ativaworkspace\Inventory;
use GlpiPlugin\Ativaworkspace\Job;
use GlpiPlugin\Ativaworkspace\JobStep;
use GlpiPlugin\Ativaworkspace\MachineAction;
use GlpiPlugin\Ativaworkspace\MachineIdentity;
use GlpiPlugin\Ativaworkspace\ProvisioningEngine;
use GlpiPlugin\Ativaworkspace\StepType;
use GlpiPlugin\Ativaworkspace\VpnProfile;
use GlpiPlugin\Ativaworkspace\WorkspaceConfig;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API do executor do Workspace (servico Windows nas maquinas).
 *
 * Autenticacao por token Bearer proprio do Workspace (nao usa sessao). O unico
 * segredo Microsoft que pode trafegar e um TAP curto, gerado sob demanda para
 * a etapa ENTRA_LOGIN; ele nunca e persistido ou devolvido em logs. Resultados
 * contem apenas subestado e prova de ingresso (AzureAdJoined + TenantId).
 */
final class ApiController extends AbstractController
{
    private function checkAuth(Request $request): ?JsonResponse
    {
        if (!WorkspaceConfig::apiEnabled()) {
            return $this->error('API_DISABLED', 'A API do Workspace está desabilitada.', 503);
        }
        $header = trim((string) $request->headers->get('Authorization', ''));
        if (!preg_match('/^Bearer\s+([^\s]+)$/D', $header, $matches)) {
            return $this->error('UNAUTHORIZED', 'Token Bearer ausente ou inválido.', 401);
        }
        $expected = WorkspaceConfig::apiToken();
        if ($expected === '' || !hash_equals($expected, $matches[1])) {
            return $this->error('FORBIDDEN', 'Token sem permissão para esta API.', 403);
        }
        return null;
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse(['error' => ['code' => $code, 'message' => $message]], $status);
    }

    /** Body JSON limitado (o executor nunca manda muito). */
    private function json(Request $request, int $maxBytes = 16384): ?array
    {
        if (strlen($request->getContent()) > $maxBytes) {
            return null;
        }
        try {
            $data = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($data) ? $data : null;
    }

    /**
     * Etapa que o executor deve tratar agora na maquina identificada por {guid}.
     * Sem etapa: 204. Com etapa: os dados nao sensiveis para conduzir o Entra.
     */
    #[Route(
        '/api/v1/machines/{guid}/step',
        name: 'ativaworkspace_api_step',
        requirements: ['guid' => '[a-fA-F0-9-]{16,64}'],
        methods: ['GET']
    )]
    public function step(Request $request, string $guid): Response
    {
        if ($error = $this->checkAuth($request)) {
            return $error;
        }
        $computersId = MachineIdentity::computerFromGuid($guid);
        if ($computersId <= 0) {
            return $this->error(
                'MACHINE_UNKNOWN',
                'Máquina não vinculada de forma única ao inventário. Aguarde o inventário do Wallpaper/Updater e confira o hostname no GLPI.',
                404
            );
        }

        $next = ProvisioningEngine::executorNextStep($computersId);
        if ($next === null) {
            return new JsonResponse(null, 204);
        }

        $type = (string) $next['step']['step_type'];
        $response = [
            'job_id'  => (int) $next['job']['id'],
            'step_id' => (int) $next['step']['id'],
            'type'    => $type,
        ];
        // Payload sob a chave do tipo (o executor le somente a correspondente).
        $payloadKey = match ($type) {
            StepType::SOFTWARE       => 'software',
            StepType::CONFIGURATION  => 'configuration',
            default                  => 'entra',
        };
        $response[$payloadKey] = $next['payload'];
        return new JsonResponse($response);
    }

    /**
     * Subestado do executor (PRECHECK, OPENING_*, VERIFYING_JOIN...). Sem segredos.
     */
    #[Route('/api/v1/steps/{stepId}/progress', name: 'ativaworkspace_api_progress', requirements: ['stepId' => '\d+'], methods: ['POST'])]
    public function progress(Request $request, int $stepId): Response
    {
        if ($error = $this->checkAuth($request)) {
            return $error;
        }
        $body = $this->json($request);
        if ($body === null) {
            return $this->error('INVALID_JSON', 'Corpo inválido.', 400);
        }
        $jobId = $this->jobForStep($stepId);
        if ($jobId === 0) {
            return $this->error('STEP_NOT_FOUND', 'Etapa não encontrada.', 404);
        }

        try {
            ProvisioningEngine::executorProgress(
                $jobId,
                $stepId,
                (string) ($body['substate'] ?? ''),
                mb_substr((string) ($body['log'] ?? ''), 0, 200)
            );
        } catch (\RuntimeException $exception) {
            return $this->error('REJECTED', $exception->getMessage(), 409);
        }
        return new JsonResponse(['ok' => true], 202);
    }

    /**
     * Resultado da etapa Entra: WAITING_HUMAN (tela de login pronta), SUCCESS
     * (com prova de ingresso) ou FAILED. Nunca recebe senha.
     */
    #[Route('/api/v1/steps/{stepId}/result', name: 'ativaworkspace_api_result', requirements: ['stepId' => '\d+'], methods: ['POST'])]
    public function result(Request $request, int $stepId): Response
    {
        if ($error = $this->checkAuth($request)) {
            return $error;
        }
        $body = $this->json($request);
        if ($body === null) {
            return $this->error('INVALID_JSON', 'Corpo inválido.', 400);
        }
        $jobId = $this->jobForStep($stepId);
        if ($jobId === 0) {
            return $this->error('STEP_NOT_FOUND', 'Etapa não encontrada.', 404);
        }

        // So metadados nao sensiveis. Qualquer campo estranho e ignorado.
        $meta = [
            'azure_ad_joined' => ($body['azure_ad_joined'] ?? null) === true,
            'device_id'       => mb_substr((string) ($body['device_id'] ?? ''), 0, 64),
            'tenant_id'       => mb_substr((string) ($body['tenant_id'] ?? ''), 0, 64),
        ];
        try {
            ProvisioningEngine::executorResult(
                $jobId,
                $stepId,
                (string) ($body['result'] ?? ''),
                mb_substr((string) ($body['message'] ?? ''), 0, 200),
                $meta
            );
        } catch (\RuntimeException $exception) {
            return $this->error('REJECTED', $exception->getMessage(), 409);
        }
        return new JsonResponse(['ok' => true], 202);
    }

    /** Job atual dono da etapa (a etapa tem que ser a etapa corrente do job). */
    /**
     * Gera um TAP (senha temporaria) para a conta do provisionamento desta
     * etapa. O executor usa para automatizar o login na tela do Entra. O codigo
     * e de uso unico e nao e registrado.
     */
    #[Route('/api/v1/steps/{stepId}/tap', name: 'ativaworkspace_api_tap', requirements: ['stepId' => '\d+'], methods: ['POST'])]
    public function tap(Request $request, int $stepId): Response
    {
        if ($error = $this->checkAuth($request)) {
            return $error;
        }
        $jobId = $this->jobForStep($stepId);
        if ($jobId === 0) {
            return $this->error('STEP_NOT_FOUND', 'Etapa não encontrada.', 404);
        }
        if (!WorkspaceConfig::graphConfigured()) {
            return $this->error('GRAPH_OFF', 'Microsoft Graph não configurado.', 503);
        }

        global $DB;
        $job = $DB->request(['SELECT' => ['upn'], 'FROM' => \GlpiPlugin\Ativaworkspace\Job::getTable(), 'WHERE' => ['id' => $jobId], 'LIMIT' => 1])->current();
        $upn = is_array($job) ? (string) ($job['upn'] ?? '') : '';
        if ($upn === '') {
            return $this->error('NO_UPN', 'Provisionamento sem conta Microsoft (UPN).', 422);
        }

        try {
            $tap = \GlpiPlugin\Ativaworkspace\GraphClient::createTap($upn);
        } catch (\RuntimeException $exception) {
            Event::log(Event::LEVEL_WARNING, 'entra', 'Falha ao gerar TAP (executor): ' . $exception->getMessage(), [], $jobId, $stepId);
            return $this->error('TAP_FAILED', $exception->getMessage(), 422);
        }

        Event::log(Event::LEVEL_SECURITY, 'entra', 'TAP gerado para o executor', ['validade_min' => $tap['lifetime_minutes']], $jobId, $stepId);
        return new JsonResponse(['upn' => $upn, 'tap' => $tap['code'], 'lifetime_minutes' => $tap['lifetime_minutes']]);
    }

    /**
     * Baixa o instalador enviado do app da etapa SOFTWARE corrente. Token Bearer;
     * o executor confere o SHA-256 (cabecalho) contra o arquivo baixado.
     */
    #[Route('/api/v1/steps/{stepId}/installer', name: 'ativaworkspace_api_installer', requirements: ['stepId' => '\d+'], methods: ['GET'])]
    public function installer(Request $request, int $stepId): Response
    {
        if ($error = $this->checkAuth($request)) {
            return $error;
        }

        global $DB;
        $step = $DB->request(['FROM' => JobStep::getTable(), 'WHERE' => ['id' => $stepId], 'LIMIT' => 1])->current();
        if (!is_array($step) || (string) $step['step_type'] !== StepType::SOFTWARE) {
            return $this->error('NOT_SOFTWARE', 'Etapa não encontrada ou não é de software.', 404);
        }
        // So a etapa corrente do job pode servir o arquivo.
        $jobId = (int) $step[JobStep::JOB_FK];
        $job = $DB->request(['SELECT' => ['plugin_ativaworkspace_jobsteps_id'], 'FROM' => Job::getTable(), 'WHERE' => ['id' => $jobId], 'LIMIT' => 1])->current();
        if (!is_array($job) || (int) $job['plugin_ativaworkspace_jobsteps_id'] !== $stepId) {
            return $this->error('STEP_NOT_CURRENT', 'Esta etapa não está em execução.', 409);
        }

        $app = new Application();
        if (!$app->getFromDB((int) $step['plugin_ativaworkspace_applications_id'])) {
            return $this->error('APP_NOT_FOUND', 'Aplicativo da etapa não encontrado.', 404);
        }
        $stored = (string) ($app->fields['file_stored_name'] ?? '');
        $path = $stored !== '' ? InstallerStorage::path($stored) : null;
        if ($path === null || !is_file($path)) {
            return $this->error('FILE_MISSING', 'Instalador não disponível para esta etapa.', 404);
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', 'application/octet-stream');
        $response->headers->set('X-Installer-Sha256', (string) ($app->fields['file_sha256'] ?? ''));
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * Etapa OpenVPN corrente do job, da maquina que pede (GUID). Null se a etapa
     * nao e OpenVPN, nao esta em execucao ou pertence a outra maquina.
     *
     * @return array{step: array<string, mixed>, config: array<string, mixed>, job_id: int}|JsonResponse
     */
    private function currentVpnStep(int $stepId, string $guid): array|JsonResponse
    {
        global $DB;

        $step = $DB->request(['FROM' => JobStep::getTable(), 'WHERE' => ['id' => $stepId], 'LIMIT' => 1])->current();
        $config = is_array($step) ? json_decode((string) ($step['config'] ?? ''), true) : null;
        if (!is_array($step) || (string) $step['step_type'] !== StepType::CONFIGURATION || !VpnProfile::isVpnConfig($config)) {
            return $this->error('NOT_VPN', 'Etapa não encontrada ou não é OpenVPN.', 404);
        }
        if (in_array((string) $step['status'], [JobStep::SUCCESS, JobStep::FAILED, JobStep::SKIPPED, JobStep::CANCELED], true)) {
            return $this->error('STEP_CLOSED', 'Esta etapa já foi encerrada.', 409);
        }
        $jobId = (int) $step[JobStep::JOB_FK];
        $job = $DB->request(['SELECT' => ['computers_id', 'plugin_ativaworkspace_jobsteps_id'], 'FROM' => Job::getTable(), 'WHERE' => ['id' => $jobId], 'LIMIT' => 1])->current();
        if (!is_array($job) || (int) $job['plugin_ativaworkspace_jobsteps_id'] !== $stepId) {
            return $this->error('STEP_NOT_CURRENT', 'Esta etapa não está em execução.', 409);
        }
        // O perfil e as credenciais so vao para o computador do provisionamento.
        $guid = mb_strtolower(trim($guid));
        if (!preg_match('/^[a-f0-9-]{16,64}$/D', $guid) || MachineIdentity::computerFromGuid($guid) !== (int) $job['computers_id']) {
            Event::log(Event::LEVEL_SECURITY, 'provisioning', 'Pedido de VPN de outra máquina recusado', [], $jobId, $stepId);
            return $this->error('WRONG_MACHINE', 'Esta etapa pertence a outro computador.', 403);
        }
        return ['step' => $step, 'config' => $config, 'job_id' => $jobId];
    }

    /** Baixa o .zip do perfil do OpenVPN da etapa corrente (SHA-256 no cabecalho). */
    #[Route('/api/v1/steps/{stepId}/vpn-profile', name: 'ativaworkspace_api_vpn_profile', requirements: ['stepId' => '\d+'], methods: ['GET'])]
    public function vpnProfile(Request $request, int $stepId): Response
    {
        if ($error = $this->checkAuth($request)) {
            return $error;
        }
        $vpn = $this->currentVpnStep($stepId, (string) $request->query->get('guid', ''));
        if ($vpn instanceof JsonResponse) {
            return $vpn;
        }
        $stored = (string) ($vpn['config']['vpn_file'] ?? '');
        $path = $stored !== '' ? InstallerStorage::path($stored) : null;
        if ($path === null || !is_file($path)) {
            return $this->error('FILE_MISSING', 'Perfil do OpenVPN não disponível para esta etapa.', 404);
        }
        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', 'application/zip');
        $response->headers->set('X-Installer-Sha256', (string) ($vpn['config']['vpn_file_sha256'] ?? ''));
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * Usuario e senha da VPN do funcionario, para a etapa OpenVPN corrente e
     * so para o computador do job. Nunca vai para log; e apagada do servidor
     * quando a etapa conclui.
     */
    #[Route('/api/v1/steps/{stepId}/vpn-credentials', name: 'ativaworkspace_api_vpn_credentials', requirements: ['stepId' => '\d+'], methods: ['POST'])]
    public function vpnCredentials(Request $request, int $stepId): Response
    {
        if ($error = $this->checkAuth($request)) {
            return $error;
        }
        $body = $this->json($request) ?? [];
        $vpn = $this->currentVpnStep($stepId, (string) ($body['machine_guid'] ?? ''));
        if ($vpn instanceof JsonResponse) {
            return $vpn;
        }

        global $DB;
        $job = $DB->request(['SELECT' => ['vpn_user', 'vpn_secret'], 'FROM' => Job::getTable(), 'WHERE' => ['id' => $vpn['job_id']], 'LIMIT' => 1])->current();
        $user = is_array($job) ? (string) ($job['vpn_user'] ?? '') : '';
        $password = is_array($job) ? VpnProfile::decryptSecret((string) ($job['vpn_secret'] ?? '')) : '';
        if ($user === '' || $password === '') {
            return $this->error('NO_VPN_CREDENTIALS', 'Provisionamento sem usuário/senha da VPN (já usados ou não informados).', 422);
        }
        Event::log(Event::LEVEL_SECURITY, 'provisioning', 'Credenciais da VPN entregues ao executor', ['usuario' => $user], $vpn['job_id'], $stepId);
        $response = new JsonResponse(['username' => $user, 'password' => $password]);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * Inventario da maquina (programas, discos, memoria, CPU, processos).
     * Token Bearer; nenhum segredo trafega. Corpo maior que os demais.
     */
    #[Route('/api/v1/machines/{guid}/inventory', name: 'ativaworkspace_api_inventory', requirements: ['guid' => '[a-fA-F0-9-]{16,64}'], methods: ['POST'])]
    public function inventory(Request $request, string $guid): Response
    {
        if ($error = $this->checkAuth($request)) {
            return $error;
        }
        // Inventario pode passar de 16 KB; aceita ate 512 KB.
        if (strlen($request->getContent()) > 512 * 1024) {
            return $this->error('TOO_LARGE', 'Inventário grande demais.', 413);
        }
        try {
            $data = json_decode($request->getContent(), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error('INVALID_JSON', 'Corpo inválido.', 400);
        }
        // IP de onde o servico falou com o GLPI (ex.: o da VPN), visto pelo servidor.
        if (is_array($data)) {
            $data['network'] = is_array($data['network'] ?? null) ? $data['network'] : [];
            $data['network']['server_seen_ip'] = mb_substr((string) $request->getClientIp(), 0, 45);
        }
        if (!is_array($data) || !Inventory::store($guid, $data)) {
            return $this->error('MACHINE_UNKNOWN', 'Máquina não vinculada de forma única ao inventário.', 404);
        }
        return new JsonResponse(['ok' => true], 202);
    }

    /** Proxima acao pendente da maquina (ex.: desinstalar programa). 204 se nao ha. */
    #[Route('/api/v1/machines/{guid}/action', name: 'ativaworkspace_api_action', requirements: ['guid' => '[a-fA-F0-9-]{16,64}'], methods: ['GET'])]
    public function action(Request $request, string $guid): Response
    {
        if ($error = $this->checkAuth($request)) {
            return $error;
        }
        $computersId = MachineIdentity::computerFromGuid($guid);
        if ($computersId <= 0) {
            return $this->error('MACHINE_UNKNOWN', 'Máquina não vinculada ao inventário.', 404);
        }
        $next = MachineAction::nextForComputer($computersId);
        if ($next === null) {
            return new JsonResponse(null, 204);
        }
        return new JsonResponse($next);
    }

    /** Resultado de uma acao da maquina. */
    #[Route('/api/v1/machines/{guid}/actions/{id}/result', name: 'ativaworkspace_api_action_result', requirements: ['guid' => '[a-fA-F0-9-]{16,64}', 'id' => '\d+'], methods: ['POST'])]
    public function actionResult(Request $request, string $guid, int $id): Response
    {
        if ($error = $this->checkAuth($request)) {
            return $error;
        }
        $computersId = MachineIdentity::computerFromGuid($guid);
        if ($computersId <= 0) {
            return $this->error('MACHINE_UNKNOWN', 'Máquina não vinculada ao inventário.', 404);
        }
        // o resultado pode trazer os detalhes da acao (ex.: gravacao da assinatura)
        $body = $this->json($request, 65536);
        if ($body === null) {
            return $this->error('INVALID_JSON', 'Corpo inválido.', 400);
        }
        $details = is_array($body['details'] ?? null) ? $body['details'] : [];
        if (!MachineAction::report($id, $computersId, ($body['ok'] ?? null) === true, (string) ($body['message'] ?? ''), $details)) {
            return $this->error('ACTION_NOT_FOUND', 'Ação não encontrada para esta máquina.', 404);
        }
        return new JsonResponse(['ok' => true], 202);
    }

    /**
     * Certificado aprovado (.pfx em base64 + senha) para a acao de instalacao em
     * andamento desta maquina. Nunca vai para log; entregue no maximo 3 vezes.
     */
    #[Route('/api/v1/machines/{guid}/actions/{id}/certificate', name: 'ativaworkspace_api_action_certificate', requirements: ['guid' => '[a-fA-F0-9-]{16,64}', 'id' => '\d+'], methods: ['POST'])]
    public function actionCertificate(Request $request, string $guid, int $id): Response
    {
        if ($error = $this->checkAuth($request)) {
            return $error;
        }
        $computersId = MachineIdentity::computerFromGuid($guid);
        if ($computersId <= 0) {
            return $this->error('MACHINE_UNKNOWN', 'Máquina não vinculada ao inventário.', 404);
        }
        $claim = MachineAction::claimCertificate($id, $computersId);
        $payload = $claim !== null && class_exists(\GlpiPlugin\Ativacentral\CertRequests::class)
            ? \GlpiPlugin\Ativacentral\CertRequests::installPayload($claim['request_id'], $computersId)
            : null;
        if ($payload === null) {
            Event::log(Event::LEVEL_SECURITY, 'machine', 'Pedido de certificado recusado', ['acao' => $id, 'computador' => $computersId]);
            return $this->error('CERTIFICATE_UNAVAILABLE', 'Certificado não liberado para esta máquina.', 403);
        }
        Event::log(Event::LEVEL_SECURITY, 'machine', 'Certificado entregue para instalação', ['acao' => $id, 'computador' => $computersId]);
        $response = new JsonResponse($payload);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }

    #[Route('/api/v1/machines/{guid}/actions/{id}/signature', name: 'ativaworkspace_api_action_signature', requirements: ['guid' => '[a-fA-F0-9-]{16,64}', 'id' => '\d+'], methods: ['POST'])]
    public function actionSignature(Request $request, string $guid, int $id): Response
    {
        if ($error = $this->checkAuth($request)) {
            return $error;
        }
        $computersId = MachineIdentity::computerFromGuid($guid);
        if ($computersId <= 0) {
            return $this->error('MACHINE_UNKNOWN', 'Máquina não vinculada ao inventário.', 404);
        }
        $payload = class_exists(\GlpiPlugin\Ativaassinatura\Jobs::class)
            ? \GlpiPlugin\Ativaassinatura\Jobs::payloadForAction($id, $computersId)
            : null;
        if ($payload === null) {
            return $this->error('SIGNATURE_UNAVAILABLE', 'Assinatura não encontrada para esta máquina.', 404);
        }
        $response = new JsonResponse($payload);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }

    /** Assinatura atual lida no computador (Ativa Assinatura > Buscar assinatura atual). */
    #[Route('/api/v1/machines/{guid}/actions/{id}/signature-read', name: 'ativaworkspace_api_action_signature_read', requirements: ['guid' => '[a-fA-F0-9-]{16,64}', 'id' => '\d+'], methods: ['POST'])]
    public function actionSignatureRead(Request $request, string $guid, int $id): Response
    {
        if ($error = $this->checkAuth($request)) {
            return $error;
        }
        $computersId = MachineIdentity::computerFromGuid($guid);
        if ($computersId <= 0) {
            return $this->error('MACHINE_UNKNOWN', 'Máquina não vinculada ao inventário.', 404);
        }
        $body = $this->json($request, 6 * 1024 * 1024);
        if ($body === null) {
            return $this->error('INVALID_PAYLOAD', 'Conteúdo inválido ou grande demais.', 400);
        }
        $stored = class_exists(\GlpiPlugin\Ativaassinatura\Jobs::class)
            && \GlpiPlugin\Ativaassinatura\Jobs::storeCurrent($id, $computersId, $body);
        if (!$stored) {
            return $this->error('SIGNATURE_READ_UNKNOWN', 'Pedido de leitura não encontrado para esta máquina.', 404);
        }
        return new JsonResponse(['stored' => true], 202);
    }

    private function jobForStep(int $stepId): int
    {
        global $DB;

        $step = $DB->request(['SELECT' => [JobStep::JOB_FK], 'FROM' => JobStep::getTable(), 'WHERE' => ['id' => $stepId], 'LIMIT' => 1])->current();
        return is_array($step) ? (int) $step[JobStep::JOB_FK] : 0;
    }
}
