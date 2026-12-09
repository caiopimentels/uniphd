<?php

// Funções do sistema, sem sessão, cabeçalhos ou CSRF: usado pelo cron
// (bootstrap_cli.php) e pelo webhook do WhatsApp.

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/notificacoes.php';
require_once __DIR__ . '/financeiro.php';
require_once __DIR__ . '/turmas.php';
require_once __DIR__ . '/cripto.php';
require_once __DIR__ . '/integracao_bancaria.php';
require_once __DIR__ . '/cobranca_bancaria.php';
require_once __DIR__ . '/certificado_banco.php';
require_once __DIR__ . '/documentos_aluno.php';
require_once __DIR__ . '/documentos_emitidos.php';
require_once __DIR__ . '/avisos_banco.php';
require_once __DIR__ . '/portal.php';
require_once __DIR__ . '/portal_site.php';
require_once __DIR__ . '/calendario.php';
require_once __DIR__ . '/certificado.php';
require_once __DIR__ . '/rate_limit.php';
require_once __DIR__ . '/smtp_mailer.php';
require_once __DIR__ . '/auditoria.php';
require_once __DIR__ . '/listagem.php';
require_once __DIR__ . '/listas_academico.php';
require_once __DIR__ . '/colunas_telas.php';
require_once __DIR__ . '/cupons.php';
require_once __DIR__ . '/contratos.php';
require_once __DIR__ . '/protocolos.php';
require_once __DIR__ . '/whatsapp.php';
require_once __DIR__ . '/avisos.php';
require_once __DIR__ . '/seguranca_arquivos.php';
require_once __DIR__ . '/email_imap.php';
require_once __DIR__ . '/email_mime.php';
require_once __DIR__ . '/email_caixa.php';
require_once __DIR__ . '/materiais.php';
require_once __DIR__ . '/videoaulas.php';
require_once __DIR__ . '/cobranca_alunos.php';
require_once __DIR__ . '/trancamento.php';
require_once __DIR__ . '/cancelar_matricula.php';
require_once __DIR__ . '/postits.php';
require_once __DIR__ . '/avisos_cobranca.php';
require_once __DIR__ . '/album_turma.php';
