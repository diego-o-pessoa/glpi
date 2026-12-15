<?php

declare(strict_types=1);

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

// Base das telas: so quem tem o direito do Ativa Assinatura (Perfil).
Session::checkLoginUser();
if (!PluginAtivaassinaturaProfile::canView()) {
    throw new AccessDeniedHttpException();
}
