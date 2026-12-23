# TomTicket → GLPI: migração e comunicação (proposta, ainda não feita)

Pedido de 23/12/2026: trazer os chamados abertos do TomTicket para o GLPI e, até a
virada (mês seguinte), atender tudo pelo GLPI com a conversa indo e voltando. A
proposta foi apresentada e ficou guardada para depois; **nada foi implementado**.

## Etapa 1: migração dos chamados abertos

- Tela nova, só do T.I., com os chamados abertos do departamento do T.I. no TomTicket.
- Conferir antes de gravar: solicitante, responsável, categoria, prioridade, chamado ou melhoria.
- Entra com a data original, a conversa e os anexos, sem e-mail para ninguém.
- Recebe o próximo número do GLPI e guarda o protocolo do TomTicket para busca.
- Chamados abertos direto no GLPI não mudam e não vão para o TomTicket.
- Possível repetido (mesma pessoa e assunto parecido) aparece como "Parece ser o
  chamado #45": ligar ao existente, criar novo ou ignorar. Cada protocolo entra uma vez só.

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

## API do TomTicket v2.0 (só a documentação foi lida, nada testado com a conta)

- Base `https://api.tomticket.com/v2.0/`, cabeçalho `Authorization: Bearer <token>`,
  3 requisições por segundo (acima disso, 429). OpenAPI em `/v2.0/openapi.json`.
- Ler: `ticket/list` (50 por página, `last_update_ge`, `department_id`, `situation`),
  `ticket/detail?ticket_id=`, `department/list`, `department/operator/list`, `customer/list`.
- Escrever (form-data): `ticket/reply/operator`, `ticket/operator/link`, `ticket/finish`,
  `ticket/comment`, `ticket/new`.
- Limites: resposta pela API não manda e-mail ao usuário e sai no nome do atendente
  vinculado lá; texto sem formatação (a base de conhecimento cita 512 letras); comentários
  internos não aparecem na documentação de leitura; sem aviso automático (webhook) na API.

## Falta decidir

1. Token da API, criado por um administrador (Administração → Configurações da Conta →
   Integrações e Automação → API, com "Pode criar e modificar dados"). Vai numa tela do
   GLPI, criptografado; nunca no chat nem no Git.
2. Quais departamentos do TomTicket são do T.I.
3. Se o GLPI manda o e-mail ao usuário quando o T.I. responde.
