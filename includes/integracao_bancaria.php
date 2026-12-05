<?php

// Liga o sistema à integração bancária, a peça única do banco (usada também
// por outros sistemas), que fica FORA da pasta do sistema:
//   servidor: /var/www/integracao_bancaria  (ao lado de /var/www/uniphd)
//   local:    Programcao/integracao_bancaria (ao lado de sistema_keyla)
// Em outro lugar: define('INTEGRACAO_BANCARIA_DIR', '/caminho') no config.php.
//
// Lá fica a conversa com o banco (endereços, formatos, boleto, leitura das
// respostas). Aqui ficam o que é deste sistema: credenciais e certificados
// (contas_bancarias), cache do token, auditoria (banco_chamadas) e as
// regras das parcelas. Ver CLAUDE.md da pasta da integração.

// Menor versão da integração com que este sistema funciona.
const INTEGRACAO_BANCARIA_VERSAO_MINIMA = '1.3';

// Integrações que este sistema já sabe usar. Banco novo na pasta da
// integração aparece nas telas, mas só liga depois de entrar aqui.
const INTEGRACOES_DO_SISTEMA = ['itau'];

// O firewall do Itaú (CloudFront) responde 403 "Request blocked" a
// requisições sem User-Agent — e o cURL do PHP não manda um por padrão.
const ITAU_USER_AGENT = 'UniPHD/1.0';

(function () {
    $pasta = defined('INTEGRACAO_BANCARIA_DIR') ? INTEGRACAO_BANCARIA_DIR : dirname(__DIR__, 2) . '/integracao_bancaria';
    if (!is_file($pasta . '/carregar.php')) {
        define('INTEGRACAO_BANCARIA_PROBLEMA', 'A pasta da integração bancária não foi encontrada em ' . $pasta
            . '. Boletos, Pix e avisos do banco não funcionam até ela ser instalada.');
        error_log('[Integração bancária] ' . INTEGRACAO_BANCARIA_PROBLEMA);
        return;
    }
    require_once $pasta . '/carregar.php';
    if (version_compare(INTEGRACAO_BANCARIA_VERSAO, INTEGRACAO_BANCARIA_VERSAO_MINIMA, '<')
        || (int) INTEGRACAO_BANCARIA_VERSAO !== (int) INTEGRACAO_BANCARIA_VERSAO_MINIMA) {
        define('INTEGRACAO_BANCARIA_PROBLEMA', 'A integração bancária instalada é a versão ' . INTEGRACAO_BANCARIA_VERSAO
            . ', e este sistema precisa da ' . (int) INTEGRACAO_BANCARIA_VERSAO_MINIMA . '.x (a partir da ' . INTEGRACAO_BANCARIA_VERSAO_MINIMA . ').');
        error_log('[Integração bancária] ' . INTEGRACAO_BANCARIA_PROBLEMA);
    }
})();

// Problema na instalação da integração (para o aviso no topo), ou null.
function problemaIntegracaoBancaria(): ?string
{
    return defined('INTEGRACAO_BANCARIA_PROBLEMA') ? INTEGRACAO_BANCARIA_PROBLEMA : null;
}

/**
 * Bancos da pasta da integração, com 'no_sistema' = este sistema já sabe
 * usar. Sem a pasta, lista vazia.
 */
function integracoesBancariasDisponiveis(): array
{
    if (!function_exists('bancosIntegrados')) {
        return [];
    }
    $lista = [];
    foreach (bancosIntegrados() as $chave => $banco) {
        $lista[$chave] = $banco + ['no_sistema' => in_array($chave, INTEGRACOES_DO_SISTEMA, true)];
    }
    return $lista;
}

// Nome curto da integração da conta ("Itaú"), ou null sem integração.
function nomeIntegracaoConta(?string $integracao): ?string
{
    if (!$integracao || $integracao === 'nenhuma') {
        return null;
    }
    return integracoesBancariasDisponiveis()[$integracao]['nome_curto'] ?? $integracao;
}

/**
 * Certificado (mTLS) da conta para a chamada ao banco, ou null. Com
 * certificado instalado ele é sempre enviado (também no sandbox, onde é
 * opcional): assim o teste já valida o par antes da produção.
 */
function certificadoConexaoConta(array $conta): ?array
{
    if (!temCertificadoApi($conta)) {
        return null;
    }
    return [
        'arquivo' => $conta['api_certificado_arquivo'],
        'chave' => $conta['api_chave_arquivo'],
        'senha' => descriptografar($conta['api_chave_senha_cripto']),
    ];
}

/**
 * O "contato" que a integração do Itaú usa para falar com este sistema:
 * pedir o token (com cache), registrar a chamada na auditoria e o
 * certificado da conta.
 */
function contextoItau(PDO $pdo, array $conta): array
{
    return [
        'token' => fn (bool $forcarNovo = false) => obterTokenItau($pdo, $conta, $forcarNovo),
        'registrar' => function (string $operacao, string $metodo, string $url, $requisicao, ?int $status, $resposta, ?string $correlacao, int $ms, string $mensagem = '') use ($pdo, $conta) {
            registrarChamadaBanco($pdo, $conta, $operacao, $metodo, $url, $requisicao, $status, $resposta, $correlacao, $ms, $mensagem);
        },
        'certificado' => certificadoConexaoConta($conta),
        'user_agent' => ITAU_USER_AGENT,
        // Boleto com Pix barrado na última vez: vai direto pela Cobrança v2.
        'sem_boleto_pix' => boletoPixBarradoConta($conta),
    ];
}

// Quanto tempo vale um "Boleto com Pix barrado": depois disso a próxima
// emissão tenta o Pix de novo (e percebe sozinha quando o banco liberar).
const HORAS_REVER_BOLETO_PIX = 24;

function acessosConta(array $conta): array
{
    return json_decode((string) ($conta['api_acessos'] ?? ''), true) ?: [];
}

function boletoPixBarradoConta(array $conta): bool
{
    $pix = acessosConta($conta)['apis']['boleto_pix'] ?? null;
    return $pix && $pix['liberado'] === false && !empty($pix['em'])
        && strtotime($pix['em']) > time() - HORAS_REVER_BOLETO_PIX * 3600;
}

/**
 * Guarda o que se descobriu dos acessos da conta. $apis: [chave => ['liberado', 'status', 'detalhe']];
 * $completa = conferência de todas (troca tudo); senão só atualiza as chaves dadas.
 */
function guardarAcessosConta(PDO $pdo, int $contaId, array $apis, ?string $escopos = null, bool $completa = false): void
{
    $stmt = $pdo->prepare('SELECT api_acessos FROM contas_bancarias WHERE id = ?');
    $stmt->execute([$contaId]);
    $atual = $completa ? [] : (json_decode((string) $stmt->fetchColumn(), true) ?: []);
    $agora = date('Y-m-d H:i:s');
    foreach ($apis as $chave => $api) {
        $atual['apis'][$chave] = $api + ['em' => $agora];
    }
    if ($completa) {
        $atual['em'] = $agora;
        $atual['escopos'] = $escopos;
    }
    $pdo->prepare('UPDATE contas_bancarias SET api_acessos = ? WHERE id = ?')
        ->execute([json_encode($atual, JSON_UNESCAPED_UNICODE), $contaId]);
}
