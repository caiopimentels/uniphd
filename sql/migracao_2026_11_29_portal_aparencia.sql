-- Aparência geral do portal (Portal › Editor visual › Aparência): cor de
-- fundo, cor de destaque, fontes, botões, topo, largura e animações, em JSON.
-- Vazio = o visual padrão (o do site da UniPHD).
ALTER TABLE configuracoes
    ADD COLUMN portal_aparencia TEXT DEFAULT NULL;
