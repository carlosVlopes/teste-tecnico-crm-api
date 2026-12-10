## APP_API_KEY 
    Problema
        * variavel de ambiante APP_API_KEY não configurada deixa passar rotas de escrita (POST, PUT e DELETE)"
    Local
        * app/Http/Middleware/CheckApiKey.php
    Impacto
        * leads salvos sem a verificacao da APP_API_KEY
    Risco
        * risco alto, caso esqueça de preencher, mas como é no .env acredito que seja dificil de esquecer em um ambiente de producao
    Recomendação
        * bloquear as rotas no middleware
    Justificativa
        * mesmo que seja dificil esquecer de preencher no ambiente de producao, acredito que vale criar um teste para verificar 
    Alteração implementada (se houver)
        * implementacao feita no commit "fix: blocking post routes when APP_API_KEY in not configured"
    Testes
        * tests/Feature/LeadApiTest.php::test_post_routes_are_blocked_when_api_key_is_not_configured()

## POST/PUT permitem gravar external_id, raw_payload e synced_at
    Problema
        * poder salvar o external_id, raw_payload e synced_at pelo post/put
    Local
        * app/Models/Lead.php -> sem fillable
        * app/Http/Controllers/LeadController.php -> $request->all()
    Impacto
        * leads com dados que só sao salvos no sync  
    Risco
        * risco alto, preechendo informacoes que vem apenas do sync
    Recomendação
        * fillable no model e validate no controller em vez de $request->all()
    Justificativa
        * a api interna nao pode salvar ou editar um lead com dados que so vem do sync 
    Alteração implementada (se houver)
        * implementacao feita no commit "fix: blocking sync leads fields in the post and put requests"
    Testes
        * tests/Feature/LeadApiTest.php
            * test_create_ignores_fields_controlled_by_sync
            * test_update_ignores_fields_controlled_by_sync

## sem validacao de status 
    Problema
        * poder salvar o status que quiser
    Local
        * app/Http/Requests/StoreLeadRequest.php -> sem validate de status
    Impacto
        * leads salvos com status que nao existem 
    Risco
        * risco alto, sem validacao se o status existe  
    Recomendação
        * validacao de status no app\Http\Requests\StoreLeadRequest.php
        * e puxar os status igual ao sources
    Justificativa
        * na api interna nao pode haver status diferentes ao da api central
    Alteração implementada (se houver)
        * implementacao feita no commit "fix: validate lead status against CRM central statuses"
    Testes
        * tests/Feature/LeadApiTest.php
            * test_create_lead_rejects_invalid_status
            * test_create_lead_with_valid_status
            * test_create_lead_accepts_status_defined_only_in_crm
            * test_create_lead_with_null_status_defaults_to_new
            * test_create_lead_without_status_defaults_to_new
            * test_update_rejects_invalid_status
            * test_update_accepts_status_defined_only_in_crm 
            * test_update_without_status_does_not_call_crm

## Permitir editar lead com o mesmo email enviado no body
    Problema
        * nao poder editar o lead caso enviar o email no body (sendo o email cadastrado no lead)
    Local
        * app\Http\Controllers\LeadController.php -> regra unique sem ignore()
    Impacto
        * erro ao tentar editar lead enviando o email no body
    Risco
        * risco baixo, apenas um bloqueio na edicao  
    Recomendação
        * regra unique ignorando o próprio lead
    Justificativa
        * permitir editar o lead caso envie o email no body
    Alteração implementada (se houver)
        * implementacao feita no commit "fix: allow send email in the body put request"
    Testes
        * tests/Feature/LeadApiTest.php
            * test_update_accepts_the_lead_own_email
            * test_update_rejects_email_of_another_lead
    Observações
        * como a api permite enviar o email no body, nao faz sentido dar erro ao enviar o mesmo email 

## Permitir editar notes de um lead fechado
    Problema
        * nao poder editar notes em um lead fechado
    Local
        * app\Http\Controllers\LeadController.php 
    Impacto
        * bloqueio de editar notes de um lead fechado 
    Risco
        * risco baixo, apenas um bloqueio na edicao do lead  
    Recomendação
        * só notes pode mudar, reenviar os mesmos valores não bloqueia
        * verificar se outros campos estao diff no put  
    Justificativa
        * permitir editar o notes de um lead fechado para caso o time comercial precisse anotar alguma coisa no lead fechado
    Alteração implementada (se houver)
        * implementacao feita no commit "fix: allow editing only notes on closed leads"
    Testes
        * tests/Feature/LeadApiTest.php
            * closedStatusProvider
            * test_closed_lead_cannot_change_status
            * test_closed_lead_accepts_update_without_status
            * test_closed_lead_accepts_update_resending_same_status
            * test_closed_lead_cannot_change_fields_other_than_notes
            * test_closed_lead_accepts_full_payload_with_unchanged_values
    Observações
        * é uma modificao simples de implementar e acredito que possa ser util para o time comercial   

## cache para os sources/statuses do CRM central
    Problema
        * criar um lead novo depende do CRM central estar no ar
    Local
        * app\Services\CrmApiClient.php
        * app\Http\Requests\StoreLeadRequest.php
    Impacto
        * erro ao tentar adicionar ou editar um lead
    Risco
        * risco alto, se o CRM central cair, nao podemos adicionar ou editar um lead  
    Recomendação
        * redis cache nos sources/statuses que vem do CRM central
    Justificativa
        * permitir adicionar ou editar lead mesmo com o CRM central fora do ar
    Alteração implementada (se houver)
        * implementacao feita no commit "fix: adding redis cache on the CRM central sources/statuses"
    Testes
        * tests\Feature\CrmLookupCacheTest.php
    Observações 
        * necessario adicionar redis ao projeto
        * configurar as variáveis CACHE_DRIVER, REDIS_*, CRM_API_TIMEOUT e CRM_LOOKUP_CACHE_TTL. 

## pagination
    Problema
        * GET /leads devolve todos os leads de uma vez, sem paginacao
    Local
        * app\Http\Controllers\LeadController.php -> index com ->get()
    Impacto
        * tempo de resposta cresce muito junto com a quantidade de leads (10.000 leads -> media de 17,6s)
    Risco
        * risco alto, quanto mais leads na base mais lenta fica a listagem, podendo dar timeout no dashboard
    Recomendação
        * paginacao seguindo o mesmo padrao do /leads do CRM central (page, per_page e meta)
    Justificativa
        * manter o mesmo padrao da api central 
        * per_page padrao 50 e maximo 100, igual ao CRM central
        * valores invalidos tratados igual ao CRM central (per_page=0/abc -> 50, per_page=500 -> 100, page=abc -> 1)
        * ordenacao por created_at e id, para nao repetir/pular leads entre as paginas quando o created_at for igual
        * mantido o campo total no nivel de cima para nao quebrar quem ja consome a api
    Alteração implementada (se houver)
        * implementacao feita no commit "feat: paginate leads list following CRM central pattern"
    Testes
        * tests/Feature/LeadApiTest.php
            * test_list_leads_is_paginated_like_crm_central
            * test_list_leads_accepts_page_and_per_page
            * test_list_leads_breaks_created_at_ties_by_id_across_pages
            * test_list_leads_normalizes_per_page_like_crm_central (perPageProvider)
            * test_list_leads_invalid_page_falls_back_to_first_page
            * test_list_leads_page_beyond_last_returns_empty_data
            * test_list_leads_meta_total_respects_filters

            * teste de carga no GET /leads (media / p99 em ms):

            | Média / p99 (ms) | Sem paginação     | Com paginação |
            |------------------|-------------------|---------------|
            | 100 leads        | 3.161 / 3.799     | 3.571 / 3.978 |
            | 5.000 leads      | 5.755 / 13.118    | 3.802 / 5.059 |
            | 10.000 leads     | 17.628 / 22.048   | 3.537 / 4.174 |
    Observações
        * com paginacao o tempo nao cresce mais com a quantidade de leads (10.000 leads: media 5x menor e vazao 7x maior, 0,81 -> 5,51 req/s)
        * os ~3,5s que sobram sao fila do php artisan serve, que atende uma requisicao por vez; os valores absolutos ficam inflados, o que vale é a comparacao
        * o summary ainda faz 6 count() na tabela inteira a cada chamada, deixei por conta que acredito que o dashboard utilize os dados do summary

## filtros combinados nao funciona
    Problema
        * filtro combinado nao funciona corretamente
    Local
        * app/Http/Controllers/LeadController.php
    Impacto
        * nao é possivel realizar uma pesquisa com os 3 filtros
    Risco
        * risco alto, pois acredito que o filtro de pesquisa do dashboard utilize as 3 possibilidades    
    Recomendação
        * ajuste nos filtros no controller
    Justificativa
        * possibilitar o time comercial a fazer uma busca completa
    Alteração implementada (se houver)
        * implementacao feita no commit "fix: fixing the search query with all parameters"
    Testes
        * tests/Feature/LeadApiTest.php
            * test_can_search_leads
            * test_search_matches_name_email_or_company
            * test_search_does_not_override_status_and_source_filters
            * test_empty_filters_are_ignored

## erros da api nao estao padronizados
    Problema
        * response das requests com erro sem padronizacao 
    Local
        * app\Exceptions\Handler.php
    Impacto
        * impacto ruim para quem esta integrando a api
    Risco
        * risco medio, nao modifica nada no fluxo da api mas modifica o response que pode gerar algum erro para quem ja utiliza      
    Recomendação
        * padronizacao das respostas de erro no mesmo padrao ao da CRM central
    Justificativa
        * uma api com erros padronizados é melhor para a integracao  
    Alteração implementada (se houver)
        * implementacao feita no commit "fix: standardize API errors following CRM central format"
    Testes
        * tests\Feature\ErrorFormatTest.php
    Observações
        * Como a API é utilizada em dashboard, deixei as messages no retorno em pt-br
    
Esses foram alguns pontos que verifique e desenvolvi o ajuste, encontrei muitos outros pontos para melhoria ou correção, mas como a data de entrega é hoje 10/12 não consegui realizar todos os ajustes, segue abaixo outros pontos para melhoria ou correção:

    - Sync de leads do CRM central não está puxando todos os leads das páginas disponiveis
    - Sync de leads sem timeout, retry e logs 
    - Lead externo apagado localmente volta no proximo sync
    - O summary do /leads esta fazendo querys para pegar as quantidades, da para colocar um groupBy
    - No banco de dados o email e external_id esta sem chave unique
    - Source no PUT não esta sendo validado 
    - Um novo filtro no /leads, colocar um orderby para o dashboard conseguir ordenar pelo campo necessario
    - Um versionamento para a API seria muito bom para evitar erros de deploy ao implementar uma nova funcionalidade, exemplo: pagination no /leads (api/v1, api/v2)
    - Verificaria a possibilidade de um Webhook com a CRM central e manteria o sync uma vez ao dia para conferir  

## Algumas dúvidas
    - Lead apagado localmente deve continuar apagado após o sync?
    - O dashboard depende de receber a lista inteira? pois com o pagination iria quebrar.
    - Exigir APP_API_KEY nas routes de GET?
    - Como tratar o lead duplicado entre o POST e o sync?
    - Adicionei o Redis para Cache, teria que verificar se é possivel na estrutura do projeto.
