# TomTicket → GLPI: migração e comunicação

Pedido de 23/12/2026: trazer os chamados abertos do TomTicket para o GLPI e, até a
virada (mês seguinte), atender tudo pelo GLPI com a conversa indo e voltando.
**Etapa 1 feita** (testada só com uma API simulada, falta usar com a conta real);
etapas 2 e 3 só quando o usuário pedir.

## Etapa 1: importação dos chamados em aberto (feita)

Chamados › Importar do TomTicket (`ativacentral/front/tomticket.import.php`,
`src/TomTicket.php`, `src/TomTicketImport.php`). Regras do usuário:

- Número sempre do GLPI, na ordem da data de abertura: no fim da importação os chamados mais antigos ficam com
  os menores números e os que já estavam no GLPI mudam (etiqueta "era #N"). Melhorias recebem o próximo número delas.
  O protocolo do TomTicket vira selo e entra na busca.
- Vêm a situação e o status; só chamados do T.I. (departamentos marcados em Conexão), só os em aberto.
- Mesma lista de Chamados; melhoria vai para Melhorias, já aprovada por quem importou.
- Tela mostra o que vem e os detalhes antes de gravar. Entra com a data original, a conversa e os
  anexos, sem e-mail nem aviso. SLA conta a partir da importação; a 1ª resposta é a do TomTicket.
- Parecido com chamado já aberto no GLPI (mesma pessoa e assunto): aviso, desmarcado. Cada chamado entra uma vez só.
- Nada é alterado no TomTicket: até a etapa 2, resposta nova lá não chega aqui (nem o contrário).

## Etapa 2: comunicação até a virada

| No TomTicket | No GLPI |
|---|---|
| Usuário abre um chamado | Aparece na lista com o selo TomTicket |
| Usuário responde ou anexa | Entra na conversa e avisa o responsável |
| Recebe a resposta e os anexos | O T.I. responde |
| Muda o atendente | Assume ou troca o responsável |
| É finalizado com a solução | O T.I. finaliza |

- Envio na hora; o que vem de lá chega em alguns minutos (o GLPI consulta).
- Envio que falhar é repetido e fica marcado "não enviado". Nota privada fica só no GLPI.
- Testar com um chamado antes de ligar para todos.

## Etapa 3: virada

Fechar a abertura no TomTicket, fazer a última busca e desligar a ligação.

## API do TomTicket v2.0 (só a documentação foi lida; testar com a conta)

- Base `https://api.tomticket.com/v2.0/`, cabeçalho `Authorization: Bearer <token>`,
  3 requisições por segundo (acima disso, 429). OpenAPI em `/v2.0/openapi.json`.
- Ler: `ticket/list` (50 por página, `last_update_ge`, `department_id`, `situation`),
  `ticket/detail?ticket_id=`, `department/list`, `department/operator/list`, `customer/list`.
- Escrever (form-data): `ticket/reply/operator`, `ticket/operator/link`, `ticket/finish`,
  `ticket/comment`, `ticket/new`.
- Limites: resposta pela API não manda e-mail ao usuário e sai no nome do atendente
  vinculado lá; texto sem formatação (a base de conhecimento cita 512 letras); comentários
  internos não aparecem na documentação de leitura; sem aviso automático (webhook) na API.

## Falta decidir (etapa 2)

1. Token com "Pode criar e modificar dados" (para só importar, leitura basta).
2. Se o GLPI manda o e-mail ao usuário quando o T.I. responde.
