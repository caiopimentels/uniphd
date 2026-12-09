<?php

// Cancelar ou excluir matrícula (modal_cancelar_matricula.php). As duas
// ações não têm volta: quem confirma digita o CPF do aluno — evita cancelar
// o aluno errado num clique.

// O que foi digitado no termo confere com o CPF do aluno?
function confirmacaoAlunoConfere(?string $cpf, string $digitado): bool
{
    $cpf = preg_replace('/\D/', '', (string) $cpf);
    return strlen($cpf) === 11 && preg_replace('/\D/', '', $digitado) === $cpf;
}

/**
 * Exclui a matrícula e todas as parcelas dela (inclusive as pagas, que saem
 * do caixa). Parcela que nunca passou pelo banco é apagada; a que passou
 * (boleto/Pix registrado) fica guardada no filtro "Excluídas" com o histórico
 * do banco, e o boleto ainda em aberto é baixado no banco sozinho (com nova
 * tentativa e aviso no sino se falhar).
 * Retorna ['apagadas', 'guardadas', 'pagas', 'boletos'] (quantidades).
 */
function excluirMatricula(PDO $pdo, array $matricula): array
{
    $id = (int) $matricula['id'];
    $stmt = $pdo->prepare(
        "SELECT cr.id, cr.status, cr.excluido_em, cr.valor, COALESCE(cr.valor_recebido, cr.valor) AS recebido, cr.data_recebimento,
                (SELECT COUNT(*) FROM cobrancas_bancarias cb WHERE cb.conta_receber_id = cr.id) AS no_banco,
                (SELECT COUNT(*) FROM cobrancas_bancarias cb WHERE cb.conta_receber_id = cr.id AND cb.status = 'registrada') AS boleto_aberto
         FROM contas_receber cr WHERE cr.matricula_id = ?"
    );
    $stmt->execute([$id]);
    $parcelas = $stmt->fetchAll();
    $r = ['apagadas' => 0, 'guardadas' => 0, 'pagas' => 0, 'boletos' => 0];

    $pdo->beginTransaction();
    try {
        foreach ($parcelas as $p) {
            $estavaPaga = $p['status'] === 'pago' && !$p['excluido_em'];
            $r['pagas'] += $estavaPaga ? 1 : 0;
            if (!(int) $p['no_banco']) {
                $pdo->prepare('DELETE FROM contas_receber WHERE id = ?')->execute([$p['id']]);
                $r['apagadas']++;
                continue;
            }
            if (!$p['excluido_em']) {
                $pdo->prepare("UPDATE contas_receber SET status = 'cancelado', excluido_em = NOW() WHERE id = ?")->execute([$p['id']]);
                registrarHistoricoParcela($pdo, (int) $p['id'], 'cancelamento', 'Excluída junto com a matrícula'
                    . ($estavaPaga ? ' — estava paga (' . formatMoney((float) $p['recebido']) . ($p['data_recebimento'] ? ' em ' . formatDate($p['data_recebimento']) : '') . ') e saiu do caixa' : '')
                    . ((int) $p['boleto_aberto'] && $p['status'] !== 'pago' ? ' — boleto será baixado no banco' : ''));
            }
            $r['boletos'] += (int) $p['boleto_aberto'] ? 1 : 0;
            $r['guardadas']++;
        }
        // As guardadas perdem o laço com a matrícula, que deixa de existir.
        $pdo->prepare('UPDATE contas_receber SET matricula_id = NULL WHERE matricula_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM certificados WHERE matricula_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM matriculas WHERE id = ?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    if ($r['boletos']) {
        agendarBaixaBoletosCancelados();
    }
    sincronizarDocumentosAluno($pdo, (int) $matricula['aluno_id']); // pode ter saído da inadimplência
    return $r;
}
