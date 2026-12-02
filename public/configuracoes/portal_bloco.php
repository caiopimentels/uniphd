<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirPortal();

// Criar / editar um bloco do site do portal (qualquer tipo).
$pdo = getDB();
$tipos = tiposBlocoPortal();
$paginas = paginasPortal($pdo);
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);

$imagens = [];
if ($id) {
    $stmt = $pdo->prepare('SELECT * FROM portal_blocos WHERE id = ?');
    $stmt->execute([$id]);
    $bloco = $stmt->fetch();
    if (!$bloco) {
        flash('danger', 'Bloco não encontrado.');
        redirect('/configuracoes/portal_visual.php');
    }
    $bloco['config'] = configBloco($bloco);
    $stmt = $pdo->prepare('SELECT * FROM portal_banner_imagens WHERE bloco_id = ? ORDER BY ordem, id');
    $stmt->execute([$id]);
    $imagens = $stmt->fetchAll();
} else {
    $tipo = array_key_exists($_GET['tipo'] ?? $_POST['tipo'] ?? '', $tipos) ? ($_GET['tipo'] ?? $_POST['tipo']) : 'banner';
    $paginaInicial = buscarPaginaPortal($pdo, 'id', (int) ($_GET['pagina'] ?? $_POST['pagina_id'] ?? 0)) ?? buscarPaginaPortal($pdo, 'chave', 'inicio');
    $bloco = [
        'tipo' => $tipo, 'pagina_id' => $paginaInicial['id'], 'regiao' => ($_GET['regiao'] ?? $_POST['regiao'] ?? 'topo') === 'fim' ? 'fim' : 'topo',
        'titulo' => ['turmas' => 'Turmas com inscrições abertas', 'faq' => 'Perguntas frequentes', 'saudacao' => 'Olá',
            'diferenciais' => 'Por que escolher a gente', 'depoimentos' => 'Veja o que nossos alunos falam da gente'][$tipo] ?? '',
        'texto' => '', 'largura' => 'inteira', 'altura' => 'media',
        'publico' => $tipos[$tipo][3] ? 'alunos' : ($tipo === 'destaque' ? 'visitantes' : 'todos'), 'exibir_de' => null, 'exibir_ate' => null, 'ativo' => 1,
        'config' => match ($tipo) {
            'imagem_texto' => ['lado' => 'esquerda', 'botao_texto' => 'Saiba mais'],
            'chamada' => ['botao_texto' => 'Quero me inscrever', 'botao_link' => '/portal/turmas.php'],
            'faq' => ['itens' => [['pergunta' => '', 'resposta' => '']]],
            'destaque' => ['botao_texto' => 'Ver cursos e turmas', 'botao_link' => '/portal/turmas.php', 'whatsapp' => true, 'whatsapp_texto' => 'Falar no WhatsApp'],
            'diferenciais' => ['estilo' => 'escuro', 'itens' => [['icone' => 'bi-hand-index-thumb', 'titulo' => '', 'texto' => '']]],
            'depoimentos' => ['estilo' => 'claro'],
            default => [],
        },
    ];
}
$tipo = $bloco['tipo'];
$posicao = isset($_GET['posicao']) || isset($_POST['posicao']) ? (int) ($_GET['posicao'] ?? $_POST['posicao']) : null;
$erros = [];
// Aberto dentro do painel do editor visual (portal_visual.php).
$embed = !empty($_GET['embed']) || !empty($_POST['embed']);

// Botão "Excluir imagem": tira na hora (com confirmação na tela).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $id && in_array(input('acao'), ['excluir_imagem', 'excluir_imagem_bloco'], true)) {
    if (input('acao') === 'excluir_imagem') {
        $stmt = $pdo->prepare('SELECT * FROM portal_banner_imagens WHERE id = ? AND bloco_id = ?');
        $stmt->execute([(int) ($_POST['imagem_id'] ?? 0), $id]);
        $imagemApagar = $stmt->fetch();
        if ($imagemApagar) {
            $pdo->prepare('DELETE FROM portal_banner_imagens WHERE id = ?')->execute([$imagemApagar['id']]);
            apagarImagemPortal($imagemApagar['imagem']);
        }
    } elseif (!empty($bloco['config']['imagem'])) {
        apagarImagemPortal($bloco['config']['imagem']);
        $configSem = $bloco['config'];
        unset($configSem['imagem'], $configSem['imagem_enquadramento']);
        $pdo->prepare('UPDATE portal_blocos SET config = ? WHERE id = ?')->execute([$configSem ? json_encode($configSem, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, $id]);
    }
    registrarAtividade('portal', 'edicao', 'Imagem excluída do bloco do portal: ' . ($bloco['titulo'] ?: $tipos[$bloco['tipo']][0]));
    responderJson(['ok' => true]);
}

// Envio na hora, sem precisar Salvar: imagens novas do banner/depoimentos,
// troca de uma imagem, a foto do bloco e a imagem de fundo. Depois a tela
// recarrega e a foto já aparece na moldura de enquadrar e na prévia.
// Enquadramento: grava ao soltar o mouse (sem Salvar).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $id && input('acao') === 'enquadrar') {
    $valor = normalizarEnquadramento(input('valor'));
    if ((int) ($_POST['imagem_id'] ?? 0)) {
        $pdo->prepare('UPDATE portal_banner_imagens SET enquadramento = ? WHERE id = ? AND bloco_id = ?')->execute([$valor, (int) $_POST['imagem_id'], $id]);
    } else {
        $nova = $bloco['config'];
        $nova['imagem_enquadramento'] = $valor;
        $pdo->prepare('UPDATE portal_blocos SET config = ? WHERE id = ?')->execute([json_encode($nova, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]);
    }
    responderJson(['ok' => true]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $id && in_array(input('acao'), ['enviar_imagens', 'trocar_imagem', 'enviar_imagem_bloco', 'enviar_fundo'], true)) {
    $falhas = [];
    $arquivo = fn (string $campo, $i = null) => $i === null ? ($_FILES[$campo] ?? ['error' => UPLOAD_ERR_NO_FILE])
        : array_combine(['name', 'type', 'tmp_name', 'error', 'size'], array_map(fn ($k) => $_FILES[$campo][$k][$i], ['name', 'type', 'tmp_name', 'error', 'size']));
    $salvarConfig = fn (array $nova) => $pdo->prepare('UPDATE portal_blocos SET config = ? WHERE id = ?')->execute([json_encode($nova, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]);
    if (input('acao') === 'enviar_imagens') {
        $stmt = $pdo->prepare('SELECT COALESCE(MAX(ordem), 0) FROM portal_banner_imagens WHERE bloco_id = ?');
        $stmt->execute([$id]);
        $ordem = (int) $stmt->fetchColumn();
        $insere = $pdo->prepare('INSERT INTO portal_banner_imagens (bloco_id, imagem, ordem) VALUES (?, ?, ?)');
        foreach (array_keys($_FILES['novas']['name'] ?? []) as $i) {
            $upload = salvarImagemPortal($arquivo('novas', $i), 'banner');
            if ($upload['ok']) {
                $ordem += 10;
                $insere->execute([$id, $upload['url'], $ordem]);
            } else {
                $falhas[] = ($_FILES['novas']['name'][$i] ?: 'Imagem') . ': ' . $upload['mensagem'];
            }
        }
    } elseif (input('acao') === 'trocar_imagem') {
        $stmt = $pdo->prepare('SELECT * FROM portal_banner_imagens WHERE id = ? AND bloco_id = ?');
        $stmt->execute([(int) ($_POST['imagem_id'] ?? 0), $id]);
        $atual = $stmt->fetch();
        $upload = $atual ? salvarImagemPortal($arquivo('arquivo'), 'banner') : ['ok' => false, 'mensagem' => 'Imagem não encontrada.'];
        if ($upload['ok']) {
            $pdo->prepare('UPDATE portal_banner_imagens SET imagem = ?, enquadramento = NULL WHERE id = ?')->execute([$upload['url'], $atual['id']]);
            apagarImagemPortal($atual['imagem']);
        } else {
            $falhas[] = $upload['mensagem'];
        }
    } else {
        $upload = salvarImagemPortal($arquivo('arquivo'), input('acao') === 'enviar_fundo' ? 'fundo' : 'bloco');
        if ($upload['ok']) {
            $nova = $bloco['config'];
            if (input('acao') === 'enviar_fundo') {
                apagarImagemPortal($nova['visual']['imagem'] ?? null);
                $nova['visual'] = array_merge(is_array($nova['visual'] ?? null) ? $nova['visual'] : [], ['imagem' => $upload['url'], 'fundo' => 'imagem']);
            } else {
                apagarImagemPortal($nova['imagem'] ?? null);
                $nova['imagem'] = $upload['url'];
                unset($nova['imagem_enquadramento']);
            }
            $salvarConfig($nova);
        } else {
            $falhas[] = $upload['mensagem'];
        }
    }
    registrarAtividade('portal', 'edicao', 'Imagem enviada para o bloco do portal: ' . ($bloco['titulo'] ?: $tipos[$bloco['tipo']][0]));
    responderJson(['ok' => !$falhas, 'mensagem' => implode(' ', $falhas)]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $paginaDestino = buscarPaginaPortal($pdo, 'id', (int) input('pagina_id')) ?? buscarPaginaPortal($pdo, 'id', (int) $bloco['pagina_id']);
    $dados = [
        'pagina_id' => (int) $paginaDestino['id'],
        'regiao' => $paginaDestino['tipo'] === 'sistema' && input('regiao') === 'fim' ? 'fim' : 'topo',
        'titulo' => trim(input('titulo')) ?: null,
        'texto' => trim((string) ($_POST['texto'] ?? '')) ?: null,
        'largura' => array_key_exists(input('largura'), largurasBlocoPortal()) ? input('largura') : 'inteira',
        'altura' => array_key_exists(input('altura'), alturasBlocoPortal()) ? input('altura') : 'media',
        'publico' => array_key_exists(input('publico'), publicosBlocoPortal()) ? input('publico') : 'todos',
        'exibir_de' => input('exibir_de') ?: null,
        'exibir_ate' => input('exibir_ate') ?: null,
        'ativo' => isset($_POST['ativo']) ? 1 : 0,
    ];
    $config = $bloco['config'];
    $link = fn (string $campo) => trim(input($campo));

    if ($tipo === 'texto' && !$dados['texto']) {
        $erros[] = 'Escreva o texto do bloco.';
    }
    if (in_array($tipo, ['imagem_texto', 'chamada', 'destaque', 'diferenciais', 'depoimentos'], true)) {
        $config['texto'] = trim((string) ($_POST['config_texto'] ?? ''));
    }
    if (in_array($tipo, ['imagem_texto', 'destaque', 'diferenciais', 'depoimentos'], true)) {
        $config['etiqueta'] = mb_substr(trim(input('etiqueta')), 0, 60);
    }
    if (in_array($tipo, ['imagem_texto', 'diferenciais', 'depoimentos'], true)) {
        $config['estilo'] = input('estilo') === 'escuro' ? 'escuro' : 'claro';
    }
    if (in_array($tipo, ['imagem_texto', 'destaque'], true)) {
        $config['imagem_enquadramento'] = normalizarEnquadramento(input('imagem_enquadramento'));
        // Selos: uma frase curta por linha ("Mais de 70% de prática").
        $config['selos'] = array_values(array_filter(array_map(fn ($l) => mb_substr(trim($l), 0, 60), explode("\n", (string) ($_POST['selos'] ?? ''))), 'strlen'));
        $config['selos'] = array_slice($config['selos'], 0, 6);
    }
    if (in_array($tipo, ['imagem_texto', 'chamada', 'destaque', 'diferenciais'], true)) {
        $config['botao_texto'] = trim(input('botao_texto'));
        $config['botao_link'] = $link('botao_link');
        $config['nova_aba'] = isset($_POST['nova_aba']);
        if (!linkBannerValido($config['botao_link'])) {
            $erros[] = 'O link do botão precisa começar com https:// (ou ser um caminho do site, como /portal/turmas.php).';
        }
        if ($config['botao_link'] !== '' && $config['botao_texto'] === '') {
            $erros[] = 'Escreva o texto do botão (ou apague o link).';
        }
    }
    if ($tipo === 'destaque') {
        $config['whatsapp'] = isset($_POST['whatsapp']);
        $config['whatsapp_texto'] = mb_substr(trim(input('whatsapp_texto')), 0, 40) ?: 'Falar no WhatsApp';
        $config['whatsapp_mensagem'] = mb_substr(trim(input('whatsapp_mensagem')), 0, 300);
        if (!$dados['titulo']) {
            $erros[] = 'Escreva a frase de impacto.';
        }
    }
    if ($tipo === 'diferenciais') {
        $config['itens'] = [];
        foreach ((array) ($_POST['item_titulo'] ?? []) as $i => $tituloItem) {
            $tituloItem = trim((string) $tituloItem);
            $icone = (string) ($_POST['item_icone'][$i] ?? '');
            if ($tituloItem !== '') {
                $config['itens'][] = [
                    'icone' => array_key_exists($icone, iconesDiferenciaisPortal()) ? $icone : 'bi-check2-circle',
                    'titulo' => mb_substr($tituloItem, 0, 80),
                    'texto' => mb_substr(trim((string) ($_POST['item_texto'][$i] ?? '')), 0, 300),
                ];
            }
        }
        if (!$config['itens']) {
            $erros[] = 'Escreva pelo menos um diferencial.';
        }
    }
    if ($tipo === 'imagem_texto') {
        $config['lado'] = input('lado') === 'direita' ? 'direita' : 'esquerda';
        $temImagem = !empty($config['imagem']) || ($_FILES['imagem_bloco']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if (!$dados['titulo'] && $config['texto'] === '' && !$temImagem && !isset($_POST['rascunho'])) {
            $erros[] = 'Escreva um título ou um texto.';
        }
    }
    if ($tipo === 'chamada') {
        $coresSistema = isset($_POST['cores_sistema']);
        $config['cor_fundo'] = !$coresSistema && preg_match('/^#[0-9a-f]{6}$/i', input('cor_fundo')) ? input('cor_fundo') : null;
        $config['cor_texto'] = !$coresSistema && preg_match('/^#[0-9a-f]{6}$/i', input('cor_texto')) ? input('cor_texto') : null;
        if (!$dados['titulo'] && $config['texto'] === '') {
            $erros[] = 'Escreva a frase de destaque.';
        }
    }
    if ($tipo === 'banner') {
        $config['tempo'] = max(2, min(60, (int) ($_POST['tempo'] ?? 6) ?: 6));
        $config['efeito'] = array_key_exists(input('efeito'), efeitosBannerPortal()) ? input('efeito') : 'esmaecer';
        $config['pausar'] = isset($_POST['pausar']);
    }
    if ($tipo === 'turmas') {
        $config['limite'] = max(0, min(48, (int) ($_POST['limite'] ?? 0)));
        $config['curso_id'] = (int) ($_POST['curso_id'] ?? 0) ?: null;
    }
    if ($tipo === 'faq') {
        $config['itens'] = [];
        foreach ((array) ($_POST['pergunta'] ?? []) as $i => $pergunta) {
            $pergunta = trim((string) $pergunta);
            $resposta = trim((string) ($_POST['resposta'][$i] ?? ''));
            if ($pergunta !== '') {
                $config['itens'][] = ['pergunta' => mb_substr($pergunta, 0, 300), 'resposta' => mb_substr($resposta, 0, 3000)];
            }
        }
        if (!$config['itens']) {
            $erros[] = 'Escreva pelo menos uma pergunta.';
        }
    }
    if ($dados['exibir_de'] && $dados['exibir_ate'] && $dados['exibir_ate'] < $dados['exibir_de']) {
        $erros[] = 'A data final de exibição é antes da inicial.';
    }
    // Aparência do bloco (fundo, espaço, alinhamento, animação).
    $opcoesVisual = opcoesVisualBloco();
    $config['visual'] = [
        'fundo' => array_key_exists(input('vis_fundo'), $opcoesVisual['fundo']) ? input('vis_fundo') : '',
        'cor' => preg_match('/^#[0-9a-f]{6}$/i', input('vis_cor')) ? input('vis_cor') : null,
        'imagem' => visualBloco($config)['imagem'] ?: null,
        'escurecer' => max(0, min(90, (int) ($_POST['vis_escurecer'] ?? 55))),
        'ponta' => isset($_POST['vis_ponta']),
        'espaco' => array_key_exists(input('vis_espaco'), $opcoesVisual['espaco']) ? input('vis_espaco') : 'normal',
        'alinhar' => array_key_exists(input('vis_alinhar'), $opcoesVisual['alinhar']) ? input('vis_alinhar') : 'esquerda',
        'animar' => isset($_POST['vis_animar']),
    ];
    if (isset($_POST['vis_remover_imagem'])) {
        $config['visual']['imagem'] = null;
    }

    // Rascunho do editor visual: só guarda para a prévia, não salva nada.
    if (isset($_POST['rascunho'])) {
        guardarRascunhoBloco($id ? (string) $id : 'novo', array_merge($dados, [
            'tipo' => $tipo, 'posicao' => $posicao, 'ordem' => 0,
            'enquadramentos' => array_map(fn ($d) => normalizarEnquadramento($d['enquadramento'] ?? null), (array) ($_POST['imagens'] ?? [])),
            'config' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]));
        responderJson(['ok' => true]);
    }
    $imagensPost = (array) ($_POST['imagens'] ?? []);
    foreach ($imagensPost as $dadosImagem) {
        if (!linkBannerValido(trim((string) ($dadosImagem['link'] ?? '')))) {
            $erros[] = 'Link inválido: "' . trim((string) $dadosImagem['link']) . '". Use o endereço completo (https://...) ou um caminho do site (/portal/...).';
        }
    }
    // Imagens novas: cada uma vem com o próprio link/descrição (mesmo índice do arquivo).
    $linksNovas = array_map(fn ($l) => trim((string) $l), (array) ($_POST['novas_link'] ?? []));
    foreach ($linksNovas as $l) {
        if (!linkBannerValido($l)) {
            $erros[] = 'Link inválido: "' . $l . '". Use o endereço completo (https://...) ou um caminho do site (/portal/...).';
        }
    }

    // Imagem do bloco "imagem + texto".
    $apagar = [];
    if (!$erros && ($_FILES['vis_imagem']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $upload = salvarImagemPortal($_FILES['vis_imagem'], 'fundo');
        if ($upload['ok']) {
            $apagar[] = visualBloco($bloco['config'])['imagem'] ?: null;
            $config['visual']['imagem'] = $upload['url'];
            $config['visual']['fundo'] = 'imagem';
        } else {
            $erros[] = 'Imagem de fundo: ' . $upload['mensagem'];
        }
    } elseif (isset($_POST['vis_remover_imagem'])) {
        $apagar[] = visualBloco($bloco['config'])['imagem'] ?: null;
    }
    if (!$erros && in_array($tipo, ['imagem_texto', 'destaque'], true)) {
        if (($_FILES['imagem_bloco']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $upload = salvarImagemPortal($_FILES['imagem_bloco'], 'bloco');
            if ($upload['ok']) {
                $apagar[] = $config['imagem'] ?? null;
                $config['imagem'] = $upload['url'];
            } else {
                $erros[] = 'Imagem: ' . $upload['mensagem'];
            }
        } elseif (isset($_POST['remover_imagem_bloco'])) {
            $apagar[] = $config['imagem'] ?? null;
            $config['imagem'] = null;
        }
    }

    if (!$erros) {
        $pdo->beginTransaction();
        $jsonConfig = $config ? json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        $mudouDeLugar = $id && ((int) $bloco['pagina_id'] !== $dados['pagina_id'] || $bloco['regiao'] !== $dados['regiao']);
        if ($id) {
            $stmt = $pdo->prepare('UPDATE portal_blocos SET pagina_id = ?, regiao = ?, titulo = ?, texto = ?, largura = ?, altura = ?, publico = ?, exibir_de = ?, exibir_ate = ?, ativo = ?, config = ? WHERE id = ?');
            $stmt->execute([...array_values($dados), $jsonConfig, $id]);
            if ($mudouDeLugar) {
                // Foi para outra página: entra no fim dela.
                $stmt = $pdo->prepare('SELECT COALESCE(MAX(ordem), 0) + 10 FROM portal_blocos WHERE pagina_id = ? AND regiao = ? AND id <> ?');
                $stmt->execute([$dados['pagina_id'], $dados['regiao'], $id]);
                $pdo->prepare('UPDATE portal_blocos SET ordem = ? WHERE id = ?')->execute([(int) $stmt->fetchColumn(), $id]);
            }
        } else {
            $ordem = ordemParaInserirBloco($pdo, $dados['pagina_id'], $dados['regiao'], $dados['pagina_id'] === (int) $bloco['pagina_id'] ? $posicao : null);
            $stmt = $pdo->prepare('INSERT INTO portal_blocos (pagina_id, regiao, titulo, texto, largura, altura, publico, exibir_de, exibir_ate, ativo, config, tipo, ordem) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([...array_values($dados), $jsonConfig, $tipo, $ordem]);
            $id = (int) $pdo->lastInsertId();
        }

        if (in_array($tipo, ['banner', 'depoimentos'], true)) {
            // Imagens que já existiam: link, aba, texto, ordem, troca e remoção.
            $existentes = array_column($imagens, null, 'id');
            $atualiza = $pdo->prepare('UPDATE portal_banner_imagens SET link = ?, nova_aba = ?, texto_alternativo = ?, ordem = ?, imagem = ?, enquadramento = ? WHERE id = ?');
            foreach ($imagensPost as $imagemId => $dadosImagem) {
                $atual = $existentes[(int) $imagemId] ?? null;
                if (!$atual) {
                    continue;
                }
                if (!empty($dadosImagem['remover'])) {
                    $pdo->prepare('DELETE FROM portal_banner_imagens WHERE id = ?')->execute([$atual['id']]);
                    $apagar[] = $atual['imagem'];
                    continue;
                }
                $arquivo = $atual['imagem'];
                if (($_FILES['trocar']['error'][$imagemId] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $upload = salvarImagemPortal(array_combine(['name', 'type', 'tmp_name', 'error', 'size'], array_map(fn ($k) => $_FILES['trocar'][$k][$imagemId], ['name', 'type', 'tmp_name', 'error', 'size'])), 'banner');
                    if ($upload['ok']) {
                        $apagar[] = $arquivo;
                        $arquivo = $upload['url'];
                    } else {
                        $erros[] = 'Troca de imagem: ' . $upload['mensagem'];
                    }
                }
                $atualiza->execute([
                    trim((string) ($dadosImagem['link'] ?? '')) ?: null, !empty($dadosImagem['nova_aba']) ? 1 : 0,
                    trim((string) ($dadosImagem['texto_alternativo'] ?? '')) ?: null, (int) ($dadosImagem['ordem'] ?? 0), $arquivo,
                    $arquivo === $atual['imagem'] ? normalizarEnquadramento($dadosImagem['enquadramento'] ?? null) : null, $atual['id'],
                ]);
            }
            // Imagens novas (pode mandar várias de uma vez).
            $stmt = $pdo->prepare('SELECT COALESCE(MAX(ordem), 0) FROM portal_banner_imagens WHERE bloco_id = ?');
            $stmt->execute([$id]);
            $ordem = (int) $stmt->fetchColumn();
            $insere = $pdo->prepare('INSERT INTO portal_banner_imagens (bloco_id, imagem, link, nova_aba, texto_alternativo, ordem, enquadramento) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach (array_keys($_FILES['novas']['name'] ?? []) as $i) {
                if ($_FILES['novas']['error'][$i] === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $upload = salvarImagemPortal(array_combine(['name', 'type', 'tmp_name', 'error', 'size'], array_map(fn ($k) => $_FILES['novas'][$k][$i], ['name', 'type', 'tmp_name', 'error', 'size'])), 'banner');
                if ($upload['ok']) {
                    $ordem += 10;
                    $insere->execute([$id, $upload['url'], ($linksNovas[$i] ?? '') ?: null, !empty($_POST['novas_aba'][$i]) ? 1 : 0,
                        mb_substr(trim((string) ($_POST['novas_texto'][$i] ?? '')), 0, 150) ?: null, $ordem, normalizarEnquadramento($_POST['novas_enquadramento'][$i] ?? null)]);
                } else {
                    $erros[] = ($_FILES['novas']['name'][$i] ?: 'Imagem') . ': ' . $upload['mensagem'];
                }
            }
            // Fotos escolhidas do álbum das turmas (cópia própria do banner).
            $idsAlbum = array_filter(array_map('intval', (array) ($_POST['album_fotos'] ?? [])));
            if ($idsAlbum) {
                $stmt = $pdo->query('SELECT * FROM turma_fotos WHERE id IN (' . implode(',', $idsAlbum) . ') ORDER BY turma_id, criado_em, id');
                foreach ($stmt->fetchAll() as $foto) {
                    $linkFoto = isset($_POST['album_link_turma']) ? '/portal/turma.php?id=' . (int) $foto['turma_id'] : null;
                    $r = fotoParaBanner($pdo, $foto, $id, $linkFoto);
                    if (!$r['ok']) {
                        $erros[] = $foto['arquivo_nome'] . ': ' . $r['mensagem'];
                    }
                }
            }
        }
        $pdo->commit();
        array_map('apagarImagemPortal', array_filter($apagar));

        registrarAtividade('portal', 'edicao', 'Bloco do portal salvo: ' . ($dados['titulo'] ?: $tipos[$tipo][0]));
        flash($erros ? 'warning' : 'success', $erros ? 'Bloco salvo, mas: ' . implode(' ', $erros) : 'Salvo. Já está no site.');
        unset($_SESSION['portal_rascunhos'][$_POST['id'] ? (string) $id : 'novo']);
        if ($embed) {
            redirect('/configuracoes/portal_bloco.php?id=' . $id . '&embed=1&salvo=1');
        }
        redirect(isset($_POST['continuar']) ? '/configuracoes/portal_bloco.php?id=' . $id : '/configuracoes/portal_visual.php?pagina=' . $dados['pagina_id']);
    }
    $bloco = array_merge($bloco, $dados, ['config' => $config]);
}

$c = $bloco['config'];
$paginaAtual = buscarPaginaPortal($pdo, 'id', (int) $bloco['pagina_id']);
// Fotos dos álbuns das turmas, para usar no banner sem precisar baixar e reenviar.
$fotosAlbum = in_array($tipo, ['banner', 'depoimentos'], true) ? $pdo->query('SELECT f.id, f.turma_id, f.legenda, f.arquivo_nome, t.nome AS turma_nome, c.nome AS curso_nome
                                                FROM turma_fotos f JOIN turmas t ON t.id = f.turma_id JOIN cursos c ON c.id = t.curso_id
                                                ORDER BY t.data_inicio IS NULL, t.data_inicio DESC, t.id DESC, f.criado_em, f.id')->fetchAll() : [];
$cursos = $tipo === 'turmas' ? $pdo->query('SELECT id, nome FROM cursos WHERE ativo = 1 ORDER BY nome')->fetchAll() : [];
$config = buscarConfiguracoes($pdo);
$tamanhosSugeridos = [
    'inteira' => ['baixa' => '1800 × 300', 'media' => '1800 × 600', 'alta' => '1800 × 900'],
    'metade' => ['baixa' => '900 × 300', 'media' => '1280 × 720', 'alta' => '800 × 1000'],
    'terco' => ['baixa' => '900 × 300', 'media' => '1280 × 720', 'alta' => '800 × 1000'],
];
$rotuloTitulo = match ($tipo) {
    'saudacao' => 'Cumprimento',
    'chamada' => 'Frase de destaque',
    'destaque' => 'Frase de impacto (título grande) *',
    default => 'Título',
};

$voltar = '/configuracoes/portal_visual.php?pagina=' . (int) $bloco['pagina_id'];
$pageTitle = ($id ? 'Editar: ' : 'Novo bloco: ') . mb_strtolower($tipos[$tipo][0]);
$pageBreadcrumb = 'Portal · Site do portal · ' . $paginaAtual['titulo'];
$activeMenu = 'portal';
$pageAction = '<a href="' . e($voltar) . '" class="btn btn-outline-secondary">Cancelar</a>'
    . '<button type="submit" form="form-bloco" class="btn btn-brand"><i class="bi bi-check-lg"></i> Salvar</button>';
$layoutEmbutido = $embed;
$visual = visualBloco($c);
require __DIR__ . '/../../includes/layout_header.php';
?>
<style>
    .opcao-visual { border: 2px solid var(--border, #e6e8eb); border-radius: 10px; padding: 10px; cursor: pointer; text-align: center; display: block; height: 100%; }
    .opcao-visual .desenho { display: grid; grid-template-columns: repeat(6, 1fr); gap: 3px; margin-bottom: 6px; }
    .opcao-visual .desenho span { height: 22px; border-radius: 3px; background: #e4e7eb; }
    .opcao-visual .desenho span.cheio { background: var(--accent); }
    input:checked + .opcao-visual { border-color: var(--accent); background: var(--accent-soft); }
    .img-banner { width: 100%; aspect-ratio: 3/1; object-fit: cover; border-radius: 8px; background: #eef1f4; }
</style>

<?php if ($erros): ?>
    <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($erros as $erro): ?><li><?= e($erro) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<div id="enviando-imagem" class="position-fixed top-0 start-0 w-100 h-100 align-items-center justify-content-center" style="display: none; z-index: 2000; background: rgba(255,255,255,.7);">
    <div class="bg-dark text-white rounded-pill px-3 py-2 small"><span class="spinner-border spinner-border-sm me-2"></span>Enviando a imagem…</div>
</div>
<form method="post" id="form-bloco" enctype="multipart/form-data">
    <input type="hidden" name="id" value="<?= (int) $id ?>">
    <input type="hidden" name="tipo" value="<?= e($tipo) ?>">
    <?php if ($embed): ?><input type="hidden" name="embed" value="1"><?php endif; ?>
    <?php if ($posicao !== null): ?><input type="hidden" name="posicao" value="<?= $posicao ?>"><?php endif; ?>

    <div class="secao" style="max-width: 1000px;">
        <div class="secao-titulo"><i class="bi <?= e($tipos[$tipo][1]) ?>"></i> <?= e($tipos[$tipo][0]) ?></div>
        <p class="small text-muted"><?= e($tipos[$tipo][2]) ?></p>
        <div class="row g-3">
            <div class="col-md-8">
                <label class="form-label"><?= $rotuloTitulo ?> <?= in_array($tipo, ['chamada', 'imagem_texto', 'destaque', 'diferenciais', 'depoimentos'], true) ? '' : '<span class="text-muted small">(opcional — aparece em cima do bloco)</span>' ?></label>
                <input type="text" name="titulo" class="form-control" maxlength="150" value="<?= e($bloco['titulo']) ?>"
                       placeholder="<?= e(['saudacao' => 'Olá', 'chamada' => 'Ex.: Matrículas abertas para 2027!', 'imagem_texto' => 'Ex.: Conheça a UniPHD', 'destaque' => 'Ex.: Especialize-se em Estética com aulas 100% presenciais'][$tipo] ?? '') ?>">
                <?php if ($tipo === 'saudacao'): ?>
                    <div class="form-text">O aluno logado vê "<?= e($bloco['titulo'] ?: 'Olá') ?>, Maria!". O visitante vê o nome do portal. A frase de baixo é a "frase de boas-vindas" de <a href="/configuracoes/portal_menu.php">Menu, rodapé e ajustes</a>.</div>
                <?php endif; ?>
            </div>

            <?php if ($tipo === 'texto'): ?>
                <div class="col-12"><label class="form-label">Texto *</label><textarea name="texto" class="form-control" rows="6"><?= e($bloco['texto']) ?></textarea></div>
            <?php endif; ?>

            <?php if (in_array($tipo, ['imagem_texto', 'destaque', 'diferenciais', 'depoimentos'], true)): ?>
                <div class="col-md-4"><label class="form-label">Etiqueta <span class="text-muted small">(opcional — letrinhas acima do título)</span></label>
                    <input type="text" name="etiqueta" class="form-control" maxlength="60" value="<?= e($c['etiqueta'] ?? '') ?>" placeholder="Ex.: UniPHD · Guanambi, Bahia"></div>
            <?php endif; ?>
            <?php if (in_array($tipo, ['imagem_texto', 'diferenciais', 'depoimentos'], true)): ?>
                <div class="col-md-4"><label class="form-label">Fundo</label>
                    <select name="estilo" class="form-select"><?php foreach (estilosBlocoPortal() as $valor => $rotulo): ?><option value="<?= $valor ?>" <?= ($c['estilo'] ?? 'claro') === $valor ? 'selected' : '' ?>><?= e($rotulo) ?></option><?php endforeach; ?></select></div>
            <?php endif; ?>

            <?php if (in_array($tipo, ['imagem_texto', 'chamada', 'destaque', 'diferenciais', 'depoimentos'], true)): ?>
                <div class="col-12">
                    <label class="form-label"><?= $tipo === 'chamada' ? 'Texto menor (opcional)' : (in_array($tipo, ['imagem_texto'], true) ? 'Texto' : 'Texto embaixo do título (opcional)') ?></label>
                    <textarea name="config_texto" class="form-control" rows="<?= in_array($tipo, ['imagem_texto'], true) ? 5 : 2 ?>"><?= e($c['texto'] ?? '') ?></textarea>
                </div>
            <?php endif; ?>
            <?php if (in_array($tipo, ['imagem_texto', 'destaque'], true)): ?>
                <div class="col-12"><label class="form-label">Selos de destaque <span class="text-muted small">(opcional — uma frase curta por linha, até 6)</span></label>
                    <textarea name="selos" class="form-control" rows="3" placeholder="Mais de 70% de aulas práticas&#10;Aulas 100% presenciais&#10;Até 14x no boleto"><?= e(implode("\n", (array) ($c['selos'] ?? []))) ?></textarea></div>
            <?php endif; ?>

            <?php if (in_array($tipo, ['imagem_texto', 'chamada', 'destaque', 'diferenciais'], true)): ?>
                <div class="col-md-4"><label class="form-label">Texto do botão</label><input type="text" name="botao_texto" class="form-control" maxlength="40" value="<?= e($c['botao_texto'] ?? '') ?>"></div>
                <div class="col-md-6"><label class="form-label">Ao clicar, abrir</label><input type="text" name="botao_link" class="form-control" placeholder="https://... ou /portal/turmas.php" value="<?= e($c['botao_link'] ?? '') ?>">
                    <div class="form-text">WhatsApp: https://wa.me/55DDDNUMERO</div></div>
                <div class="col-md-2 form-check mt-md-5 ms-2"><input type="checkbox" class="form-check-input" name="nova_aba" id="nova_aba" <?= !empty($c['nova_aba']) ? 'checked' : '' ?>><label class="form-check-label small" for="nova_aba">Outra aba</label></div>
            <?php endif; ?>

            <?php if ($tipo === 'destaque'): ?>
                <div class="col-12"><div class="border rounded p-3">
                    <div class="form-check mb-2"><input type="checkbox" class="form-check-input" name="whatsapp" id="whatsapp" <?= !empty($c['whatsapp']) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="whatsapp"><i class="bi bi-whatsapp text-success"></i> Mostrar também o botão do WhatsApp</label>
                        <div class="form-text">Usa o número do WhatsApp do portal (<a href="/configuracoes/portal_menu.php">Menu, rodapé e ajustes</a>)<?= empty($config['whatsapp_numero']) ? ' — <strong>ainda não preenchido</strong>, então o botão não aparece' : '' ?>.</div></div>
                    <div class="row g-2">
                        <div class="col-md-4"><label class="form-label small mb-1">Texto do botão</label><input type="text" name="whatsapp_texto" class="form-control form-control-sm" maxlength="40" value="<?= e($c['whatsapp_texto'] ?? 'Falar no WhatsApp') ?>"></div>
                        <div class="col-md-8"><label class="form-label small mb-1">Mensagem que já vem escrita <span class="text-muted">(opcional)</span></label><input type="text" name="whatsapp_mensagem" class="form-control form-control-sm" maxlength="300" value="<?= e($c['whatsapp_mensagem'] ?? '') ?>" placeholder="Olá! Vi o portal e quero saber das próximas turmas."></div>
                    </div>
                </div></div>
            <?php endif; ?>

            <?php if (in_array($tipo, ['imagem_texto', 'destaque'], true)): ?>
                <div class="col-md-6">
                    <label class="form-label"><?= $tipo === 'destaque' ? 'Foto de fundo' : 'Imagem' ?></label>
                    <?php if (!empty($c['imagem'])): ?>
                        <div class="enq mb-2" data-proporcao="<?= $tipo === 'destaque' ? '16 / 9' : 'texto' ?>">
                            <div class="enq-moldura"><img src="<?= e($c['imagem']) ?>" alt=""></div>
                            <input type="hidden" name="imagem_enquadramento" value="<?= e($c['imagem_enquadramento'] ?? '50,50,1') ?>" data-imagem-id="0">
                        </div>
                        <button type="button" class="btn btn-sm btn-outline-danger mb-2" onclick="excluirImagem('excluir_imagem_bloco', 0, this.previousElementSibling, this)"><i class="bi bi-trash"></i> Excluir imagem</button>
                        <label class="form-label small mb-1 d-block">Trocar por outra</label>
                    <?php endif; ?>
                    <input type="file" name="imagem_bloco" class="form-control" accept="image/*" onchange="enviarNaHora('enviar_imagem_bloco', this)">
                    <?php if ($tipo === 'destaque'): ?><div class="form-text">Ideal: foto larga (1920 × 1080), com a pessoa ou o objeto à <strong>direita</strong> — o texto fica à esquerda, sobre a parte escura.</div><?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($tipo === 'imagem_texto'): ?>
                <div class="col-md-6">
                    <label class="form-label">Imagem fica</label>
                    <div class="d-flex gap-3">
                        <div class="form-check"><input type="radio" class="form-check-input" name="lado" value="esquerda" id="lado_e" <?= ($c['lado'] ?? 'esquerda') === 'esquerda' ? 'checked' : '' ?>><label class="form-check-label" for="lado_e">À esquerda do texto</label></div>
                        <div class="form-check"><input type="radio" class="form-check-input" name="lado" value="direita" id="lado_d" <?= ($c['lado'] ?? '') === 'direita' ? 'checked' : '' ?>><label class="form-check-label" for="lado_d">À direita</label></div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($tipo === 'chamada'): ?>
                <div class="col-12 form-check ms-2"><input type="checkbox" class="form-check-input" name="cores_sistema" id="cores_sistema" <?= empty($c['cor_fundo']) ? 'checked' : '' ?> onchange="document.getElementById('cores').style.display = this.checked ? 'none' : ''"><label class="form-check-label" for="cores_sistema">Usar as cores do sistema</label></div>
                <div class="col-12" id="cores" style="<?= empty($c['cor_fundo']) ? 'display:none;' : '' ?>">
                    <div class="row g-3">
                        <div class="col-md-3"><label class="form-label">Cor do fundo</label><input type="color" name="cor_fundo" class="form-control form-control-color w-100" value="<?= e($c['cor_fundo'] ?? $config['cor_primaria']) ?>"></div>
                        <div class="col-md-3"><label class="form-label">Cor do texto</label><input type="color" name="cor_texto" class="form-control form-control-color w-100" value="<?= e($c['cor_texto'] ?? '#ffffff') ?>"></div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($tipo === 'turmas'): ?>
                <div class="col-md-4"><label class="form-label">Quantas turmas mostrar</label><input type="number" name="limite" class="form-control" min="0" max="48" value="<?= (int) ($c['limite'] ?? 0) ?>"><div class="form-text">0 = todas. Com limite, aparece o link "Ver todos os cursos".</div></div>
                <div class="col-md-8"><label class="form-label">Só deste curso</label>
                    <select name="curso_id" class="form-select"><option value="">Todos os cursos</option>
                        <?php foreach ($cursos as $curso): ?><option value="<?= (int) $curso['id'] ?>" <?= (int) ($c['curso_id'] ?? 0) === (int) $curso['id'] ? 'selected' : '' ?>><?= e($curso['nome']) ?></option><?php endforeach; ?>
                    </select></div>
            <?php endif; ?>

            <?php if ($tipo === 'diferenciais'): ?>
                <div class="col-12">
                    <label class="form-label">Diferenciais</label>
                    <div id="lista-diferenciais"></div>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="adicionarDiferencial()"><i class="bi bi-plus-lg"></i> Diferencial</button>
                    <template id="modelo-diferencial">
                        <div class="border rounded p-2 mb-2 item-diferencial">
                            <div class="d-flex gap-2 mb-1">
                                <select name="item_icone[]" class="form-select form-select-sm" style="max-width: 170px" title="Ícone">
                                    <?php foreach (iconesDiferenciaisPortal() as $icone => $rotulo): ?><option value="<?= e($icone) ?>"><?= e($rotulo) ?></option><?php endforeach; ?>
                                </select>
                                <span class="fs-5 icone-previa"></span>
                                <input type="text" name="item_titulo[]" class="form-control form-control-sm" placeholder="Título (ex.: Mais de 70% de prática)" maxlength="80">
                                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="moverPergunta(this, -1)"><i class="bi bi-arrow-up"></i></button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="moverPergunta(this, 1)"><i class="bi bi-arrow-down"></i></button>
                                <button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('.item-diferencial').remove()"><i class="bi bi-x-lg"></i></button></div>
                            <textarea name="item_texto[]" class="form-control form-control-sm" rows="2" maxlength="300" placeholder="Uma frase explicando (opcional)"></textarea>
                        </div>
                    </template>
                </div>
            <?php endif; ?>

            <?php if ($tipo === 'faq'): ?>
                <div class="col-12">
                    <div id="lista-faq"></div>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="adicionarPergunta()"><i class="bi bi-plus-lg"></i> Pergunta</button>
                    <template id="modelo-faq">
                        <div class="border rounded p-2 mb-2 item-faq">
                            <div class="d-flex gap-2 mb-1"><input type="text" name="pergunta[]" class="form-control form-control-sm" placeholder="Pergunta" maxlength="300">
                                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="moverPergunta(this, -1)"><i class="bi bi-arrow-up"></i></button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="moverPergunta(this, 1)"><i class="bi bi-arrow-down"></i></button>
                                <button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('.item-faq').remove()"><i class="bi bi-x-lg"></i></button></div>
                            <textarea name="resposta[]" class="form-control form-control-sm" rows="2" placeholder="Resposta"></textarea>
                        </div>
                    </template>
                </div>
            <?php endif; ?>

            <?php if (in_array($tipo, ['avisos', 'atalhos'], true)): ?>
                <div class="col-12 small text-muted">Este bloco é montado sozinho com os dados do aluno logado — não precisa preencher nada.</div>
            <?php endif; ?>
        </div>
    </div>

    <?php if (in_array($tipo, ['banner', 'depoimentos'], true)): ?>
    <div class="secao" style="max-width: 1000px;">
        <div class="secao-titulo"><i class="bi bi-images"></i> <?= $tipo === 'depoimentos' ? 'Prints e fotos dos depoimentos' : 'Imagens' ?> <span class="text-muted small fw-normal ms-2"><?= $tipo === 'depoimentos' ? '— aparecem inteiras, em mosaico, na ordem daqui' : '— com mais de uma, elas passam sozinhas (carrossel)' ?></span></div>
        <div id="lista-existentes">
        <?php foreach ($imagens as $img): ?>
            <div class="row g-3 align-items-start border-bottom pb-3 mb-3 img-existente">
                <div class="col-md-4">
                    <div class="d-flex align-items-center gap-1 mb-1">
                        <span class="badge text-bg-light border numero-ordem"></span>
                        <button type="button" class="btn btn-sm btn-link p-0 px-1" onclick="moverExistente(this, -1)" title="Passar antes"><i class="bi bi-arrow-up"></i></button>
                        <button type="button" class="btn btn-sm btn-link p-0 px-1" onclick="moverExistente(this, 1)" title="Passar depois"><i class="bi bi-arrow-down"></i></button>
                        <button type="button" class="btn btn-sm btn-outline-danger ms-auto py-0" onclick="excluirImagem('excluir_imagem', <?= (int) $img['id'] ?>, this.closest('.img-existente'), this)"><i class="bi bi-trash"></i> Excluir imagem</button>
                    </div>
                    <input type="hidden" name="imagens[<?= (int) $img['id'] ?>][ordem]" class="campo-ordem" value="<?= (int) $img['ordem'] ?>">
                    <?php if ($tipo === 'banner'): ?>
                        <div class="enq enq-banner" data-proporcao="<?= e(proporcoesBannerPortal()[$bloco['largura']][$bloco['altura']] ?? '3 / 1') ?>">
                            <div class="enq-moldura"><img src="<?= e($img['imagem']) ?>" alt=""></div>
                            <input type="hidden" name="imagens[<?= (int) $img['id'] ?>][enquadramento]" value="<?= e($img['enquadramento'] ?? '50,50,1') ?>" data-imagem-id="<?= (int) $img['id'] ?>">
                        </div>
                    <?php else: ?>
                        <a href="<?= e($img['imagem']) ?>" target="_blank"><img src="<?= e($img['imagem']) ?>" alt="" class="img-banner"></a>
                    <?php endif; ?>
                    <label class="form-label small mt-2 mb-1">Trocar a imagem</label>
                    <input type="file" name="trocar[<?= (int) $img['id'] ?>]" class="form-control form-control-sm" accept="image/*" onchange="enviarNaHora('trocar_imagem', this, <?= (int) $img['id'] ?>)">
                </div>
                <div class="col-md-8">
                    <div class="row g-2">
                        <div class="col-12"><label class="form-label small mb-1">Ao clicar, abrir <span class="text-muted">(opcional)</span></label>
                            <input type="text" name="imagens[<?= (int) $img['id'] ?>][link]" class="form-control form-control-sm" placeholder="https://... ou /portal/turma.php?id=..." value="<?= e($img['link']) ?>"></div>
                        <div class="col-12"><label class="form-label small mb-1">Descrição da imagem <span class="text-muted">(para quem usa leitor de tela)</span></label>
                            <input type="text" name="imagens[<?= (int) $img['id'] ?>][texto_alternativo]" class="form-control form-control-sm" maxlength="150" value="<?= e($img['texto_alternativo']) ?>"></div>
                        <div class="col-12 d-flex gap-4">
                            <div class="form-check"><input type="checkbox" class="form-check-input" name="imagens[<?= (int) $img['id'] ?>][nova_aba]" id="aba_<?= (int) $img['id'] ?>" value="1" <?= $img['nova_aba'] ? 'checked' : '' ?>><label class="form-check-label small" for="aba_<?= (int) $img['id'] ?>">Abrir o link em outra aba</label></div>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
        <div class="p-3 rounded" style="background: var(--accent-soft);">
            <div class="fw-semibold mb-2"><i class="bi bi-plus-circle"></i> <?= $imagens ? 'Acrescentar mais imagens' : ($tipo === 'depoimentos' ? 'Escolha os prints dos depoimentos' : 'Escolha as imagens do banner') ?></div>
            <div>
                <div><label class="form-label small mb-1"><i class="bi bi-upload"></i> Enviar do computador (arte, propaganda, foto)</label>
                    <input type="file" name="novas[]" id="campo-novas" class="d-none" accept="image/*" multiple>
                    <div class="zona-novas" id="zona-novas" onclick="escolherNovas()">
                        <i class="bi bi-plus-lg fs-4 d-block"></i>
                        <span class="small">Clique para adicionar imagens — uma de cada vez ou várias juntas. Também dá para arrastar para cá.</span>
                    </div>
                    <div class="lista-novas" id="lista-novas"></div>
                    <div class="form-text">JPG, PNG ou WEBP, até 5 MB cada. Elas entram <strong>na hora</strong>, depois das que já estão; aí é só arrastar cada uma para escolher a parte que aparece.</div></div>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2 mt-3 pt-3 border-top">
                <?php if ($fotosAlbum): ?>
                    <span class="small text-muted">ou</span>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#modal-album"><i class="bi bi-images"></i> Escolher do álbum das turmas</button>
                    <span class="small" id="album-escolhidas"></span>
                <?php else: ?>
                    <span class="small text-muted"><i class="bi bi-images"></i> Também dá para usar fotos do álbum das turmas (Turma › Álbum) — ainda não há nenhuma.</span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php endif; ?>
    <?php if ($tipo === 'banner'): ?>
    <div class="secao" style="max-width: 1000px;">
        <div class="secao-titulo"><i class="bi bi-collection-play"></i> Carrossel <span class="text-muted small fw-normal ms-2">— vale quando o banner tem mais de uma imagem</span></div>
        <div class="row g-3 align-items-end">
            <div class="col-md-3">
                <label class="form-label">Tempo de cada imagem</label>
                <div class="input-group">
                    <input type="number" name="tempo" class="form-control" min="2" max="60" value="<?= (int) ($c['tempo'] ?? 6) ?>">
                    <span class="input-group-text">segundos</span>
                </div>
            </div>
            <div class="col-md-5">
                <label class="form-label">Efeito da troca</label>
                <select name="efeito" class="form-select">
                    <?php foreach (efeitosBannerPortal() as $valor => $rotulo): ?>
                        <option value="<?= $valor ?>" <?= ($c['efeito'] ?? 'esmaecer') === $valor ? 'selected' : '' ?>><?= e($rotulo) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <div class="form-check mb-2"><input type="checkbox" class="form-check-input" name="pausar" id="pausar" <?= ($c['pausar'] ?? true) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="pausar">Parar enquanto o mouse estiver em cima</label></div>
            </div>
        </div>
        <div class="form-text">As setas e os pontinhos embaixo do banner deixam a pessoa passar as imagens na hora; no celular, dá para arrastar com o dedo.</div>
    </div>
    <?php endif; ?>

    <div class="secao" style="max-width: 1000px;">
        <div class="secao-titulo"><i class="bi bi-aspect-ratio"></i> Tamanho</div>
        <div class="row g-2 mb-2">
            <?php foreach (['inteira' => 6, 'metade' => 3, 'terco' => 2] as $largura => $colunas): ?>
                <div class="col-4">
                    <input type="radio" class="btn-check" name="largura" id="largura_<?= $largura ?>" value="<?= $largura ?>" <?= $bloco['largura'] === $largura ? 'checked' : '' ?> onchange="atualizarDica()">
                    <label class="opcao-visual" for="largura_<?= $largura ?>">
                        <span class="desenho"><?php for ($i = 0; $i < 6; $i++): ?><span class="<?= $i < $colunas ? 'cheio' : '' ?>"></span><?php endfor; ?></span>
                        <span class="small fw-semibold"><?= e(largurasBlocoPortal()[$largura]) ?></span>
                    </label>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="form-text mb-3">Blocos de metade ou um terço ficam lado a lado com o próximo. No celular, todos ocupam a largura toda.</div>
        <?php if ($tipo === 'banner'): ?>
            <label class="form-label">Altura do banner</label>
            <div class="row g-2">
                <?php foreach (alturasBlocoPortal() as $altura => $rotulo): ?>
                    <div class="col-4">
                        <input type="radio" class="btn-check" name="altura" id="altura_<?= $altura ?>" value="<?= $altura ?>" <?= $bloco['altura'] === $altura ? 'checked' : '' ?> onchange="atualizarDica()">
                        <label class="opcao-visual" for="altura_<?= $altura ?>">
                            <span class="d-block mx-auto mb-1 rounded" style="width: 80%; background: var(--accent); opacity: .8; height: <?= ['baixa' => 12, 'media' => 26, 'alta' => 42][$altura] ?>px;"></span>
                            <span class="small fw-semibold"><?= e($rotulo) ?></span>
                        </label>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="alert alert-info small mt-3 mb-0" id="dica-tamanho"></div>
        <?php endif; ?>
    </div>

    <div class="secao" style="max-width: 1000px;">
        <div class="secao-titulo"><i class="bi bi-palette"></i> Aparência do bloco</div>
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label">Fundo</label>
                <select name="vis_fundo" class="form-select" id="vis_fundo" onchange="mostrarVisual()">
                    <?php foreach (opcoesVisualBloco()['fundo'] as $valor => $rotulo): ?><option value="<?= e($valor) ?>" <?= $visual['fundo'] === $valor ? 'selected' : '' ?>><?= e($rotulo) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-6 vis-so-cor"><label class="form-label">Cor do fundo</label><input type="color" name="vis_cor" class="form-control form-control-color w-100" value="<?= e($visual['cor']) ?>"></div>
            <div class="col-12 vis-so-imagem">
                <div class="row g-2 align-items-end">
                    <div class="col-md-7">
                        <label class="form-label">Imagem de fundo</label>
                        <?php if ($visual['imagem']): ?>
                            <img src="<?= e($visual['imagem']) ?>" alt="" class="w-100 rounded mb-2" style="max-height: 120px; object-fit: cover;">
                            <div class="form-check mb-1"><input type="checkbox" class="form-check-input" name="vis_remover_imagem" id="vis_remover_imagem"><label class="form-check-label small" for="vis_remover_imagem">Remover imagem</label></div>
                        <?php endif; ?>
                        <input type="file" name="vis_imagem" class="form-control" accept="image/*" onchange="enviarNaHora('enviar_fundo', this)">
                        <div class="form-text">A imagem entra assim que você escolhe.</div>
                    </div>
                    <div class="col-md-5"><label class="form-label">Escurecer a imagem</label><input type="range" class="form-range" name="vis_escurecer" min="0" max="90" step="5" value="<?= (int) $visual['escurecer'] ?>"><div class="form-text">Mais escuro = texto mais fácil de ler.</div></div>
                </div>
            </div>
            <div class="col-12 vis-com-fundo">
                <div class="form-check"><input type="checkbox" class="form-check-input" name="vis_ponta" id="vis_ponta" <?= $visual['ponta'] ? 'checked' : '' ?>><label class="form-check-label" for="vis_ponta">Fundo de ponta a ponta da tela <span class="text-muted small">(só em bloco de largura inteira)</span></label></div>
            </div>
            <div class="col-md-6">
                <label class="form-label">Espaço em volta</label>
                <div class="btn-group w-100" role="group">
                    <?php foreach (opcoesVisualBloco()['espaco'] as $valor => $rotulo): ?>
                        <input type="radio" class="btn-check" name="vis_espaco" id="vis_espaco_<?= $valor ?>" value="<?= $valor ?>" <?= $visual['espaco'] === $valor ? 'checked' : '' ?>><label class="btn btn-outline-secondary btn-sm" for="vis_espaco_<?= $valor ?>"><?= e($rotulo) ?></label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label">Textos</label>
                <div class="btn-group w-100" role="group">
                    <?php foreach (opcoesVisualBloco()['alinhar'] as $valor => $rotulo): ?>
                        <input type="radio" class="btn-check" name="vis_alinhar" id="vis_alinhar_<?= $valor ?>" value="<?= $valor ?>" <?= $visual['alinhar'] === $valor ? 'checked' : '' ?>><label class="btn btn-outline-secondary btn-sm" for="vis_alinhar_<?= $valor ?>"><?= e($rotulo) ?></label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="col-12 form-check form-switch ms-2"><input type="checkbox" class="form-check-input" role="switch" name="vis_animar" id="vis_animar" <?= $visual['animar'] ? 'checked' : '' ?>><label class="form-check-label" for="vis_animar">Aparecer com movimento suave ao rolar a página</label></div>
        </div>
    </div>

    <div class="secao" style="max-width: 1000px;">
        <div class="secao-titulo"><i class="bi bi-geo-alt"></i> Onde e para quem</div>
        <div class="row g-3">
            <div class="col-md-5">
                <label class="form-label">Página</label>
                <select name="pagina_id" class="form-select" id="pagina_id" onchange="atualizarRegiao()">
                    <?php foreach ($paginas as $p): ?>
                        <option value="<?= (int) $p['id'] ?>" data-sistema="<?= $p['tipo'] === 'sistema' ? 1 : 0 ?>" <?= (int) $p['id'] === (int) $bloco['pagina_id'] ? 'selected' : '' ?>><?= e($p['titulo']) ?><?= $p['tipo'] === 'sistema' ? ' (tela)' : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4" id="campo-regiao">
                <label class="form-label">Na tela, aparece</label>
                <select name="regiao" class="form-select">
                    <option value="topo" <?= $bloco['regiao'] === 'topo' ? 'selected' : '' ?>>Antes do conteúdo</option>
                    <option value="fim" <?= $bloco['regiao'] === 'fim' ? 'selected' : '' ?>>Depois do conteúdo</option>
                </select>
            </div>
            <div class="col-md-5">
                <label class="form-label">Mostrar para</label>
                <select name="publico" class="form-select">
                    <?php foreach (publicosBlocoPortal() as $chave => $rotulo): ?>
                        <option value="<?= e($chave) ?>" <?= $bloco['publico'] === $chave ? 'selected' : '' ?>><?= e($rotulo) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3"><label class="form-label">A partir de</label><input type="date" name="exibir_de" class="form-control" value="<?= e($bloco['exibir_de']) ?>"></div>
            <div class="col-md-3"><label class="form-label">Até</label><input type="date" name="exibir_ate" class="form-control" value="<?= e($bloco['exibir_ate']) ?>"></div>
            <div class="col-12 form-text mt-0">Datas em branco: fica no ar sem prazo. Útil para promoções que acabam sozinhas.</div>
            <div class="col-12 form-check form-switch ms-2">
                <input type="checkbox" class="form-check-input" role="switch" name="ativo" id="ativo" <?= $bloco['ativo'] ? 'checked' : '' ?>>
                <label class="form-check-label" for="ativo">Aparece no site</label>
            </div>
        </div>
    </div>

    <?php if ($embed): ?>
        <div class="barra-salvar-embutida">
            <span class="small text-muted" id="status-rascunho">As mudanças aparecem na prévia enquanto você digita.</span>
            <button type="submit" class="btn btn-brand ms-auto"><i class="bi bi-check-lg"></i> Salvar</button>
        </div>
    <?php else: ?>
    <div class="d-flex gap-2" style="max-width: 1000px;">
        <button type="submit" class="btn btn-brand"><i class="bi bi-check-lg"></i> Salvar e voltar</button>
        <button type="submit" name="continuar" value="1" class="btn btn-outline-secondary">Salvar e continuar editando</button>
    </div>
    <?php endif; ?>
<?php if ($fotosAlbum): $turmasAlbum = array_unique(array_map(fn ($f) => $f['turma_id'] . '|' . $f['curso_nome'] . ' — ' . $f['turma_nome'], $fotosAlbum)); ?>
<div class="modal fade" id="modal-album" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header"><h5 class="modal-title"><i class="bi bi-images"></i> Fotos do álbum das turmas</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <select class="form-select mb-3" style="max-width: 460px" onchange="filtrarAlbum(this.value)">
                    <option value="">Todas as turmas</option>
                    <?php foreach ($turmasAlbum as $t): [$tid, $tnome] = explode('|', $t, 2); ?><option value="<?= (int) $tid ?>"><?= e($tnome) ?></option><?php endforeach; ?>
                </select>
                <div class="grade-album">
                    <?php foreach ($fotosAlbum as $f): ?>
                        <label class="foto-album" data-turma="<?= (int) $f['turma_id'] ?>" title="<?= e($f['curso_nome'] . ' — ' . $f['turma_nome'] . ($f['legenda'] ? ': ' . $f['legenda'] : '')) ?>">
                            <input type="checkbox" class="form-check-input" name="album_fotos[]" value="<?= (int) $f['id'] ?>" form="form-bloco" onchange="contarAlbum()">
                            <img src="/turmas/album_foto.php?id=<?= (int) $f['id'] ?>&amp;tam=mini" alt="" loading="lazy">
                            <span><?= e($f['legenda'] ?: $f['turma_nome']) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <div class="form-check"><input type="checkbox" class="form-check-input" name="album_link_turma" id="album_link_turma" value="1" form="form-bloco" checked>
                    <label class="form-check-label small" for="album_link_turma">Ao clicar, abrir a página de inscrição da turma da foto <span class="text-muted">(depois de salvar dá para trocar o link de cada uma)</span></label></div>
                <button type="button" class="btn btn-brand" data-bs-dismiss="modal">Pronto</button>
            </div>
        </div>
    </div>
</div>
<style>
    .grade-album { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; }
    .foto-album { position: relative; border: 2px solid transparent; border-radius: 8px; overflow: hidden; cursor: pointer; background: var(--bs-tertiary-bg); }
    .foto-album:has(input:checked) { border-color: var(--accent); }
    .foto-album img { width: 100%; aspect-ratio: 3/2; object-fit: cover; display: block; }
    .foto-album input { position: absolute; top: 6px; left: 6px; width: 20px; height: 20px; }
    .foto-album span { display: block; font-size: 12px; padding: 3px 6px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
</style>
<?php endif; ?>
</form>

<?php require __DIR__ . '/../../includes/modal_confirmar.php'; ?>
<style>
    .zona-novas { border: 2px dashed var(--bs-border-color); border-radius: 10px; padding: 14px; text-align: center; cursor: pointer; background: var(--bs-body-bg); }
    .zona-novas.sobre, .zona-novas:hover { border-color: var(--accent); }
    .lista-novas { display: flex; flex-direction: column; gap: 10px; margin-top: 10px; }
    .lista-novas:empty { display: none; }
    .lista-novas .nova { background: var(--bs-body-bg); border-radius: 8px; padding: 10px; }
    .lista-novas img { width: 100%; aspect-ratio: 3/1; object-fit: cover; display: block; border-radius: 6px; }
</style>
<style>
    .barra-salvar-embutida { position: sticky; bottom: 0; z-index: 5; display: flex; align-items: center; gap: 10px; padding: 12px 14px; margin: 0 -16px -24px;
        background: var(--bs-body-bg); border-top: 1px solid var(--border, #e6e8eb); box-shadow: 0 -8px 20px rgba(0,0,0,.05); }
</style>
<script src="<?= e(assetUrl('/assets/js/enquadrar.js')) ?>"></script>
<script>
const ID_BLOCO = <?= (int) $id ?>;
// Foto escolhida: sobe na hora (sem Salvar) e a tela recarrega com ela na
// moldura de enquadrar. Bloco novo, ainda sem número: salva o bloco junto.
async function enviarNaHora(acao, origem, imagemId = 0) {
    const arquivos = origem instanceof HTMLInputElement ? [...origem.files] : [...origem];
    if (!arquivos.length) return;
    const grande = arquivos.find((a) => a.size > 5 * 1024 * 1024);
    if (grande) {
        if (origem instanceof HTMLInputElement) origem.value = '';
        confirmarNoModal({ titulo: 'Imagem grande demais', html: `A imagem <strong>${escapeHtml(grande.name)}</strong> tem mais de 5 MB. Diminua e escolha de novo.`, botao: 'Ok' });
        return;
    }
    if (!ID_BLOCO) { document.getElementById('form-bloco').requestSubmit(); return; }
    const aviso = document.getElementById('enviando-imagem');
    aviso.style.display = 'flex';
    const dados = new FormData();
    dados.append('acao', acao);
    dados.append('id', ID_BLOCO);
    dados.append('imagem_id', imagemId);
    arquivos.forEach((a) => dados.append(acao === 'enviar_imagens' ? 'novas[]' : 'arquivo', a));
    const r = await fetch(location.pathname, { method: 'POST', body: dados }).then((x) => x.json()).catch(() => ({ ok: false, mensagem: 'Não foi possível enviar agora.' }));
    if (!r.ok) {
        aviso.style.display = 'none';
        confirmarNoModal({ titulo: 'Não deu para enviar', html: escapeHtml(r.mensagem || 'Tente de novo.'), botao: 'Ok' });
        return;
    }
    try { sessionStorage.setItem('portal-bloco-rolagem', String(scrollY)); } catch (e) {}
    window.parent?.atualizarPrevia?.(ID_BLOCO);
    location.reload();
}
// Soltou o mouse no enquadramento: já grava (o site muda na hora).
document.addEventListener('change', (ev) => {
    const campo = ev.target;
    if (!ID_BLOCO || !campo.matches('.enq input[type=hidden][data-imagem-id]')) return;
    const dados = new FormData();
    dados.append('acao', 'enquadrar');
    dados.append('id', ID_BLOCO);
    dados.append('imagem_id', campo.dataset.imagemId);
    dados.append('valor', campo.value);
    fetch(location.pathname, { method: 'POST', body: dados }).then(() => {
        const status = document.getElementById('status-rascunho');
        if (status) status.textContent = 'Ajuste da foto salvo.';
    });
});
// Volta para onde estava depois de recarregar (e, se acabou de enviar, mostra a última foto).
(() => {
    let rolagem = null;
    try { rolagem = sessionStorage.getItem('portal-bloco-rolagem'); sessionStorage.removeItem('portal-bloco-rolagem'); } catch (e) {}
    if (rolagem !== null) addEventListener('load', () => scrollTo(0, +rolagem));
})();
// Botão "Excluir imagem": confirma e tira na hora.
async function excluirImagem(acao, imagemId, elemento, botao) {
    if (!await confirmarNoModal({ titulo: 'Excluir imagem', html: 'Excluir esta imagem? Ela sai do site na hora.', botao: 'Excluir', classeBotao: 'btn-danger' })) return;
    botao.disabled = true;
    const dados = new FormData();
    dados.append('acao', acao);
    dados.append('id', <?= (int) $id ?>);
    dados.append('imagem_id', imagemId);
    const r = await fetch(location.pathname, { method: 'POST', body: dados }).then((x) => x.json()).catch(() => null);
    if (!r?.ok) { botao.disabled = false; return; }
    window.parent?.atualizarPrevia?.(<?= (int) $id ?>);
    if (acao === 'excluir_imagem_bloco') { location.reload(); return; }
    elemento.remove();
    window.numerarExistentes?.();
}
function mostrarVisual() {
    const fundo = document.getElementById('vis_fundo').value;
    document.querySelectorAll('.vis-so-cor').forEach((el) => { el.style.display = fundo === 'cor' ? '' : 'none'; });
    document.querySelectorAll('.vis-so-imagem').forEach((el) => { el.style.display = fundo === 'imagem' ? '' : 'none'; });
    document.querySelectorAll('.vis-com-fundo').forEach((el) => { el.style.display = fundo ? '' : 'none'; });
}
mostrarVisual();
<?php if ($embed): ?>
// Editor visual: cada mudança vai como rascunho e a prévia ao lado é atualizada.
(() => {
    const form = document.getElementById('form-bloco');
    const status = document.getElementById('status-rascunho');
    let espera = null, enviando = false, deNovo = false;
    async function enviarRascunho() {
        if (enviando) { deNovo = true; return; }
        enviando = true;
        const dados = new FormData(form);
        for (const [chave, valor] of [...dados.entries()]) { if (valor instanceof File) dados.delete(chave); }
        dados.append('rascunho', '1');
        try {
            await fetch(location.pathname, { method: 'POST', body: dados });
            status.textContent = 'Prévia atualizada — falta salvar.';
            window.parent?.atualizarPrevia?.(<?= (int) $id ?>);
        } catch (e) { status.textContent = 'Não consegui atualizar a prévia.'; }
        enviando = false;
        if (deNovo) { deNovo = false; enviarRascunho(); }
    }
    const agendar = () => { clearTimeout(espera); espera = setTimeout(enviarRascunho, 450); status.textContent = 'Atualizando a prévia...'; };
    form.addEventListener('input', (ev) => { if (ev.target.type !== 'file') agendar(); });
    form.addEventListener('change', (ev) => { if (ev.target.type !== 'file') agendar(); });
    form.addEventListener('click', (ev) => { if (ev.target.closest('button[type=button]')) setTimeout(agendar, 50); });
    <?php if ($id === 0 || !empty($erros)): ?>setTimeout(enviarRascunho, 300);<?php endif; ?>
    <?php if (!empty($_GET['salvo'])): ?>window.parent?.blocoSalvo?.(<?= (int) $id ?>);<?php endif; ?>
})();
<?php endif; ?>
function atualizarRegiao() {
    const opcao = document.getElementById('pagina_id').selectedOptions[0];
    document.getElementById('campo-regiao').style.display = opcao.dataset.sistema === '1' ? '' : 'none';
}
atualizarRegiao();
<?php if (in_array($tipo, ['banner', 'depoimentos'], true)): ?>
const TAMANHOS = <?= json_encode($tamanhosSugeridos) ?>;
// Imagens novas: cada escolha SOMA à lista (o campo de arquivo comum
// substituiria a anterior). Mostra miniaturas e deixa tirar uma antes de
// salvar. Confere o limite de envio do servidor antes de mandar.
const LIMITE_ENVIO = <?= iniParaBytesPortal(ini_get('post_max_size')) ?>;
const MAX_ARQUIVOS = <?= (int) ini_get('max_file_uploads') ?>;
let novas = []; // { arquivo, link, texto, aba, enquadramento }
const TIPO_BLOCO = <?= json_encode($tipo) ?>;
const PROPORCOES = <?= json_encode(proporcoesBannerPortal()) ?>;
// Proporção do banner com o tamanho marcado agora (a moldura de enquadrar acompanha).
function proporcaoAtual() {
    const largura = document.querySelector('input[name="largura"]:checked')?.value || 'inteira';
    const altura = document.querySelector('input[name="altura"]:checked')?.value || 'media';
    return (PROPORCOES[largura] || {})[altura] || '3 / 1';
}
document.querySelectorAll('input[name="largura"], input[name="altura"]').forEach((r) => r.addEventListener('change', () => {
    document.querySelectorAll('.enq-banner').forEach((c) => { c.dataset.proporcao = proporcaoAtual(); c.redesenhar?.(); });
}));
function escolherNovas() {
    const temp = document.createElement('input');
    temp.type = 'file';
    temp.accept = 'image/*';
    temp.multiple = true;
    temp.onchange = () => somarNovas(temp.files);
    temp.click();
}
function somarNovas(arquivos) {
    const imagens = [...arquivos].filter((a) => a.type.startsWith('image/'));
    if (!imagens.length) return;
    if (ID_BLOCO) { enviarNaHora('enviar_imagens', imagens); return; }
    // Bloco ainda não salvo: salva junto com as imagens e volta já para ajustar.
    imagens.forEach((a) => novas.push({ arquivo: a, link: '', texto: '', aba: false, enquadramento: '50,50,1' }));
    mostrarNovas();
    document.getElementById('form-bloco').requestSubmit();
}
function tirarNova(i) {
    novas.splice(i, 1);
    mostrarNovas();
}
function moverNova(i, d) {
    const j = i + d;
    if (j < 0 || j >= novas.length) return;
    [novas[i], novas[j]] = [novas[j], novas[i]];
    mostrarNovas();
}
// Imagens já salvas: as setas trocam a ordem; o número é refeito ao salvar.
function numerarExistentes() {
    document.querySelectorAll('#lista-existentes .img-existente').forEach((el, i) => {
        el.querySelector('.numero-ordem').textContent = (i + 1) + <?= json_encode($tipo === 'banner' ? 'ª no carrossel' : 'ª') ?>;
        el.querySelector('.campo-ordem').value = (i + 1) * 10;
    });
}
function moverExistente(botao, d) {
    const item = botao.closest('.img-existente');
    const vizinho = d < 0 ? item.previousElementSibling : item.nextElementSibling;
    if (vizinho) d < 0 ? vizinho.before(item) : vizinho.after(item);
    numerarExistentes();
}
numerarExistentes();
function mostrarNovas() {
    const dt = new DataTransfer();
    novas.forEach((n) => dt.items.add(n.arquivo));
    document.getElementById('campo-novas').files = dt.files;
    const lista = document.getElementById('lista-novas');
    lista.querySelectorAll('img').forEach((img) => URL.revokeObjectURL(img.src));
    lista.innerHTML = '';
    const jaSalvas = document.querySelectorAll('#lista-existentes .img-existente').length;
    novas.forEach((n, i) => {
        const item = document.createElement('div');
        item.className = 'nova row g-2 align-items-start';
        item.innerHTML = `
            <div class="col-md-4"><div class="enq${TIPO_BLOCO === 'banner' ? ' enq-banner' : ''}" data-proporcao="${proporcaoAtual()}"><div class="enq-moldura"><img alt=""></div><input type="hidden" name="novas_enquadramento[${i}]" data-campo="enquadramento"></div>
                <div class="d-flex align-items-center gap-1 mt-1">
                    <span class="badge text-bg-light border">${jaSalvas + i + 1}ª · nova</span>
                    <button type="button" class="btn btn-sm btn-link p-0 px-1" onclick="moverNova(${i}, -1)" title="Passar antes"><i class="bi bi-arrow-up"></i></button>
                    <button type="button" class="btn btn-sm btn-link p-0 px-1" onclick="moverNova(${i}, 1)" title="Passar depois"><i class="bi bi-arrow-down"></i></button>
                    <span class="small text-muted text-truncate nome"></span>
                </div></div>
            <div class="col-md-8"><div class="row g-2">
                <div class="col-12"><label class="form-label small mb-1">Ao clicar, abrir <span class="text-muted">(opcional)</span></label>
                    <input type="text" name="novas_link[${i}]" class="form-control form-control-sm" placeholder="https://... ou /portal/turma.php?id=..." data-campo="link"></div>
                <div class="col-12"><label class="form-label small mb-1">Descrição da imagem <span class="text-muted">(para quem usa leitor de tela)</span></label>
                    <input type="text" name="novas_texto[${i}]" class="form-control form-control-sm" maxlength="150" data-campo="texto"></div>
                <div class="col-12 d-flex gap-4">
                    <div class="form-check"><input type="checkbox" class="form-check-input" name="novas_aba[${i}]" value="1" id="nova_aba_${i}" data-campo="aba"><label class="form-check-label small" for="nova_aba_${i}">Abrir o link em outra aba</label></div>
                    <button type="button" class="btn btn-sm btn-link text-danger p-0" onclick="tirarNova(${i})"><i class="bi bi-x-circle"></i> Tirar esta imagem</button>
                </div>
            </div></div>`;
        item.querySelector('img').src = URL.createObjectURL(n.arquivo);
        item.querySelector('.nome').textContent = n.arquivo.name;
        item.querySelectorAll('[data-campo]').forEach((campo) => {
            const chave = campo.dataset.campo;
            if (campo.type === 'checkbox') campo.checked = n[chave]; else campo.value = n[chave];
            campo.addEventListener('input', () => { n[chave] = campo.type === 'checkbox' ? campo.checked : campo.value; });
            campo.addEventListener('change', () => { n[chave] = campo.type === 'checkbox' ? campo.checked : campo.value; });
        });
        lista.appendChild(item);
    });
    if (TIPO_BLOCO === 'banner') window.ativarEnquadradores?.(lista);
    else lista.querySelectorAll('.enq-moldura').forEach((m) => { m.style.aspectRatio = 'auto'; m.querySelector('img').style.height = 'auto'; });
}
const zonaNovas = document.getElementById('zona-novas');
if (zonaNovas) {
    zonaNovas.addEventListener('dragover', (ev) => { ev.preventDefault(); zonaNovas.classList.add('sobre'); });
    zonaNovas.addEventListener('dragleave', () => zonaNovas.classList.remove('sobre'));
    zonaNovas.addEventListener('drop', (ev) => { ev.preventDefault(); zonaNovas.classList.remove('sobre'); somarNovas(ev.dataTransfer.files); });
    document.getElementById('form-bloco').addEventListener('submit', (ev) => {
        const total = novas.reduce((soma, n) => soma + n.arquivo.size, 0);
        const grande = novas.map((n) => n.arquivo).find((a) => a.size > 5 * 1024 * 1024);
        let problema = '';
        if (grande) problema = `A imagem <strong>${escapeHtml(grande.name)}</strong> tem mais de 5 MB. Diminua e escolha de novo (tire-a da lista no ✕).`;
        else if (LIMITE_ENVIO && total > LIMITE_ENVIO * 0.95) problema = `As imagens juntas passam do que o servidor aceita de uma vez (${Math.floor(LIMITE_ENVIO / 1048576)} MB). Salve com uma parte e depois acrescente o resto.`;
        else if (MAX_ARQUIVOS && novas.length > MAX_ARQUIVOS - 1) problema = `O servidor aceita até ${MAX_ARQUIVOS - 1} imagens por vez. Salve com uma parte e depois acrescente o resto.`;
        if (problema) {
            ev.preventDefault();
            confirmarNoModal({ titulo: 'Muitas imagens de uma vez', html: problema, botao: 'Ok' });
        }
    });
}

<?php if ($tipo === 'banner'): ?>
function atualizarDica() {
    const largura = document.querySelector('input[name="largura"]:checked').value;
    const altura = document.querySelector('input[name="altura"]:checked').value;
    document.getElementById('dica-tamanho').innerHTML = '<i class="bi bi-lightbulb"></i> Tamanho ideal da imagem: <strong>' + TAMANHOS[largura][altura]
        + ' pixels</strong>. Deixe textos e logos perto do centro: no celular as bordas podem ser cortadas.';
}
atualizarDica();
<?php else: ?>
function atualizarDica() {}
<?php endif; ?>
<?php else: ?>
function atualizarDica() {}
<?php endif; ?>
<?php if ($fotosAlbum): ?>
function filtrarAlbum(turma) {
    document.querySelectorAll('.foto-album').forEach((el) => { el.style.display = !turma || el.dataset.turma === turma ? '' : 'none'; });
}
function contarAlbum() {
    const n = document.querySelectorAll('[name="album_fotos[]"]:checked').length;
    document.getElementById('album-escolhidas').innerHTML = n ? '<i class="bi bi-check2-circle text-success"></i> ' + n + ' foto(s) do álbum escolhida(s) — entram ao <strong>Salvar</strong>.' : '';
}
<?php endif; ?>
<?php if ($tipo === 'diferenciais'): ?>
function adicionarDiferencial(icone = 'bi-check2-circle', titulo = '', texto = '') {
    const item = document.getElementById('modelo-diferencial').content.firstElementChild.cloneNode(true);
    const seletor = item.querySelector('[name="item_icone[]"]');
    if ([...seletor.options].some((o) => o.value === icone)) seletor.value = icone;
    const previa = () => { item.querySelector('.icone-previa').innerHTML = `<i class="bi ${seletor.value}"></i>`; };
    seletor.addEventListener('change', previa);
    previa();
    item.querySelector('[name="item_titulo[]"]').value = titulo;
    item.querySelector('[name="item_texto[]"]').value = texto;
    document.getElementById('lista-diferenciais').appendChild(item);
}
function moverPergunta(botao, direcao) {
    const item = botao.closest('.item-diferencial');
    const vizinho = direcao < 0 ? item.previousElementSibling : item.nextElementSibling;
    if (vizinho) direcao < 0 ? vizinho.before(item) : vizinho.after(item);
}
<?php foreach ((array) ($c['itens'] ?? []) as $item): ?>
adicionarDiferencial(<?= json_encode($item['icone'] ?? '') ?>, <?= json_encode($item['titulo'] ?? '') ?>, <?= json_encode($item['texto'] ?? '') ?>);
<?php endforeach; ?>
<?php endif; ?>
<?php if ($tipo === 'faq'): ?>
function adicionarPergunta(pergunta = '', resposta = '') {
    const item = document.getElementById('modelo-faq').content.firstElementChild.cloneNode(true);
    item.querySelector('[name="pergunta[]"]').value = pergunta;
    item.querySelector('[name="resposta[]"]').value = resposta;
    document.getElementById('lista-faq').appendChild(item);
}
function moverPergunta(botao, direcao) {
    const item = botao.closest('.item-faq');
    const vizinho = direcao < 0 ? item.previousElementSibling : item.nextElementSibling;
    if (vizinho) direcao < 0 ? vizinho.before(item) : vizinho.after(item);
}
<?php foreach ((array) ($c['itens'] ?? []) as $item): ?>
adicionarPergunta(<?= json_encode($item['pergunta'] ?? '') ?>, <?= json_encode($item['resposta'] ?? '') ?>);
<?php endforeach; ?>
<?php endif; ?>
</script>

<?php require __DIR__ . '/../../includes/layout_footer.php'; ?>
