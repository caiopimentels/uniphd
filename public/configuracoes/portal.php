<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirPortal();

// Ações do site do portal, chamadas pelo editor visual (portal_visual.php):
// ordem, esconder, duplicar e excluir blocos; ocultar a página; modelo de
// página de vendas.
$pdo = getDB();
$paginas = paginasPortal($pdo);
$pagina = buscarPaginaPortal($pdo, 'id', (int) ($_GET['pagina'] ?? $_POST['pagina'] ?? 0)) ?? buscarPaginaPortal($pdo, 'chave', 'inicio');
$aqui = '/configuracoes/portal_visual.php?pagina=' . (int) $pagina['id'];

// A tela de montar o site é o editor visual (portal_visual.php); aqui ficam
// só as ações que ele chama (ordem, esconder, duplicar, excluir...).
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($aqui);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = input('acao');
    $blocoId = (int) ($_POST['bloco_id'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM portal_blocos WHERE id = ? AND pagina_id = ?');
    $stmt->execute([$blocoId, $pagina['id']]);
    $bloco = $stmt->fetch();

    // Ocultar/mostrar a página (o Início não: é a capa do portal).
    if ($acao === 'alternar_pagina' && $pagina['tipo'] !== 'inicio') {
        $pdo->prepare('UPDATE portal_paginas SET ativo = 1 - ativo WHERE id = ?')->execute([$pagina['id']]);
        registrarAtividade('portal', 'edicao', ($pagina['ativo'] ? 'Página ocultada do portal: ' : 'Página mostrada no portal: ') . $pagina['titulo']);
        flash('success', $pagina['ativo'] ? '"' . $pagina['titulo'] . '" está oculta: saiu do menu e não abre mais no portal.' : '"' . $pagina['titulo'] . '" voltou a aparecer no portal.');
        redirect($aqui);
    }
    // Modelo pronto do Início voltado para venda (conteúdo do site da UniPHD).
    if ($acao === 'modelo_vendas' && $pagina['tipo'] === 'inicio') {
        $pdo->beginTransaction();
        $criados = montarInicioVendasPortal($pdo);
        $pdo->commit();
        registrarAtividade('portal', 'criacao', "Modelo de página de vendas aplicado no Início: {$criados} bloco(s)");
        flash('success', "Pronto: {$criados} blocos de venda entraram no Início (só para visitantes). Confira na prévia e mude o que quiser em cada bloco.");
        redirect($aqui);
    }
    if ($acao === 'ordenar') {
        // Arrastar e soltar (fetch): a ordem nova de cada região.
        $atualiza = $pdo->prepare('UPDATE portal_blocos SET regiao = ?, ordem = ? WHERE id = ? AND pagina_id = ?');
        foreach (['topo', 'fim'] as $regiao) {
            foreach (array_map('intval', (array) ($_POST[$regiao] ?? [])) as $posicao => $id) {
                $atualiza->execute([$regiao, ($posicao + 1) * 10, $id, $pagina['id']]);
            }
        }
        registrarAtividade('portal', 'edicao', 'Ordem dos blocos alterada: ' . $pagina['titulo']);
        responderJson(['sucesso' => true]);
    }
    if ($bloco && $acao === 'mover') {
        $stmt = $pdo->prepare('SELECT id FROM portal_blocos WHERE pagina_id = ? AND regiao = ? ORDER BY ordem, id');
        $stmt->execute([$pagina['id'], $bloco['regiao']]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $posicao = array_search((int) $bloco['id'], $ids, true);
        $destino = $posicao + (input('direcao') === 'cima' ? -1 : 1);
        if (isset($ids[$destino])) {
            [$ids[$posicao], $ids[$destino]] = [$ids[$destino], $ids[$posicao]];
            $atualiza = $pdo->prepare('UPDATE portal_blocos SET ordem = ? WHERE id = ?');
            foreach ($ids as $i => $id) {
                $atualiza->execute([($i + 1) * 10, $id]);
            }
        }
    } elseif ($bloco && $acao === 'alternar') {
        $pdo->prepare('UPDATE portal_blocos SET ativo = 1 - ativo WHERE id = ?')->execute([$bloco['id']]);
        registrarAtividade('portal', 'edicao', 'Bloco ' . ($bloco['ativo'] ? 'escondido' : 'mostrado') . ' no portal: ' . ($bloco['titulo'] ?: $bloco['tipo']));
    } elseif ($bloco && $acao === 'duplicar') {
        $pdo->beginTransaction();
        $ordem = ordemParaInserirBloco($pdo, (int) $pagina['id'], $bloco['regiao'], null);
        $copia = $bloco;
        unset($copia['id'], $copia['criado_em']);
        $copia['ordem'] = $ordem;
        $copia['titulo'] = $bloco['titulo'] ? $bloco['titulo'] . ' (cópia)' : null;
        $pdo->prepare('INSERT INTO portal_blocos (' . implode(', ', array_keys($copia)) . ') VALUES (' . implode(',', array_fill(0, count($copia), '?')) . ')')
            ->execute(array_values($copia));
        $novoId = (int) $pdo->lastInsertId();
        // As imagens são copiadas de verdade: excluir um dos blocos não pode
        // apagar a imagem do outro.
        $stmt = $pdo->prepare('SELECT * FROM portal_banner_imagens WHERE bloco_id = ?');
        $stmt->execute([$bloco['id']]);
        $insere = $pdo->prepare('INSERT INTO portal_banner_imagens (bloco_id, imagem, link, nova_aba, texto_alternativo, ordem, enquadramento) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($stmt->fetchAll() as $img) {
            $insere->execute([$novoId, copiarImagemPortal($img['imagem']), $img['link'], $img['nova_aba'], $img['texto_alternativo'], $img['ordem'], $img['enquadramento'] ?? null]);
        }
        $config = configBloco($bloco);
        if (!empty($config['imagem']) || !empty($config['visual']['imagem'])) {
            if (!empty($config['imagem'])) {
                $config['imagem'] = copiarImagemPortal($config['imagem']);
            }
            if (!empty($config['visual']['imagem'])) {
                $config['visual']['imagem'] = copiarImagemPortal($config['visual']['imagem']);
            }
            $pdo->prepare('UPDATE portal_blocos SET config = ? WHERE id = ?')->execute([json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $novoId]);
        }
        $pdo->commit();
        registrarAtividade('portal', 'criacao', 'Bloco duplicado no portal: ' . ($bloco['titulo'] ?: $bloco['tipo']));
        flash('success', 'Bloco duplicado — a cópia está no fim da página.');
    } elseif ($bloco && $acao === 'excluir') {
        $stmt = $pdo->prepare('SELECT imagem FROM portal_banner_imagens WHERE bloco_id = ?');
        $stmt->execute([$bloco['id']]);
        $imagens = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $imagens[] = configBloco($bloco)['imagem'] ?? null;
        $imagens[] = configBloco($bloco)['visual']['imagem'] ?? null;
        $pdo->prepare('DELETE FROM portal_blocos WHERE id = ?')->execute([$bloco['id']]);
        array_map('apagarImagemPortal', $imagens);
        registrarAtividade('portal', 'exclusao', 'Bloco excluído do portal: ' . ($bloco['titulo'] ?: $bloco['tipo']));
        flash('success', 'Bloco excluído.');
    }
    redirect($aqui);
}
