-- Conferência dos acessos da conta no banco (aba API do banco): o que a
-- aplicação consegue usar de verdade em cada API (emissão, Boleto com Pix,
-- consulta, avisos), testado com chamadas que não registram nada. JSON:
-- {"em": "Y-m-d H:i:s", "escopos": "...", "apis": {"boleto_pix": {"liberado": false, ...}}}.
-- A emissão usa o resultado para ir direto pelo caminho que funciona.
ALTER TABLE contas_bancarias
    ADD COLUMN api_acessos TEXT DEFAULT NULL;
