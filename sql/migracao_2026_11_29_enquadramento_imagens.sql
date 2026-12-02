-- Enquadramento das imagens do banner: a parte da foto que aparece no site
-- (o editor deixa arrastar a foto e dar zoom). "x,y,zoom", com x e y de 0 a
-- 100 (%) e zoom de 1 a 3. Vazio = centro, sem zoom.
ALTER TABLE portal_banner_imagens
    ADD COLUMN enquadramento VARCHAR(30) DEFAULT NULL AFTER texto_alternativo;
