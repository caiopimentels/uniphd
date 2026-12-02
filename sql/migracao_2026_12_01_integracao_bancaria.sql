-- Integração da conta bancária: a chave do banco na pasta da integração
-- bancária ('itau', ...) ou 'nenhuma'. Era uma lista fixa (só Itaú); agora
-- aceita os bancos novos que entram na pasta, sem mexer no banco de dados.
ALTER TABLE contas_bancarias
    MODIFY integracao VARCHAR(30) NOT NULL DEFAULT 'nenhuma';
