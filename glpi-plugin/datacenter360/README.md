# NOC 360 (plugin `datacenter360`) · v1.4.4 (base 1.4.3 da produção + escala, férias e plantão)

Seção **NOC** do GLPI: painel NOC (Zabbix × GLPI, em `../` na pasta `datacenter360`), topologia da rede e, a partir da 1.4.4,
**Escala do NOC**, **Férias da equipe** e **Plantão**.

## O que a 1.4.4 acrescenta

| Tela | O que faz |
|---|---|
| **Escala do NOC** (`front/escala.php`) | Calendário mensal, um cartão por dia com ☀ turno do dia e ☾ turno da noite (12 h). Gerada pelo rodízio de duas duplas que se alternam dia a dia (modelo de junho/2026: Ricardo/Cesar e Pedro/Samuel; David na cobertura). Clicar no dia abre a gaveta e permite trocar o analista (ajuste à mão nunca é refeito pelo rodízio). Quem está de férias aprovadas é trocado pela cobertura; sem cobertura o turno aparece em vermelho. |
| **Férias da equipe** (`front/ferias.php`) | Mesmo fluxo do RH: o analista pede, a coordenação aprova ou reprova (motivo obrigatório), cancelamento, aviso de colegas no mesmo período e de equipe abaixo do mínimo. Calendário do ano e Tabela principal por situação. Ao aprovar/cancelar a escala do período é refeita. |
| **Plantão** (`front/plantao.php`) | Sobreaviso fora do expediente: dias úteis 18:00–09:00 e fim de semana 24 h, rodízio semanal. Mostra quem está de plantão agora, quem entra na semana que vem e as próximas 12 semanas (telefone incluso). Períodos importados da planilha "Plantão Suporte Clientes 2026.xlsx" e rodízio projetado (marcado como *projeção*). |
| **Configurações** (`front/equipe.php`) | Os 5 analistas (os mesmos do quadro de horas/MTTD-MTTR do painel), ligação ao usuário do GLPI, duplas, cobertura, horários dos turnos e do plantão; e a cobrança de chamados (dias sem interação, período e geração automática). |
| **Cobrança de chamados** (`front/cobranca.php`) | Chamados em aberto sem acompanhamento, tarefa ou solução há mais de N dias: com quem estão, ficha completa e PDF executivo com gráficos (rotina horária `datacenter360cobranca`). |
| **Faixa "agora"** | No topo do painel NOC 360 e das telas novas: quem está no NOC, quem está de plantão, plantão da próxima semana e quem está de férias. |

## Direitos (Administração → Perfis → aba NOC 360)

Um só direito `plugin_datacenter360`, com bits: **Ver** (1), **Coordenar** (2: edita escala, plantão e equipe e lança férias de qualquer analista),
**Aprovar férias** (1024). Na instalação quem configura o GLPI (direito `config` com atualização) recebe tudo; os demais perfis centrais ficam só com Ver.
O analista ligado a um usuário do GLPI (Configurações) pede as próprias férias só com o direito Ver.

## Integrações (nenhuma é obrigatória)

- **Escalations**: `ferias_pendentes` (acompanhamento do prazo de decisão) e `escala_sem_cobertura` (turno das próximas 48 h sem analista). Quem recebe é definido em Escalations → Hierarquias → Regras.
- **Portal OAK**: cartão "NOC 360" com atalhos Escala, Plantão, Férias e Topologia.
- **Rotina diária** `datacenter360escala`: completa a escala e o rodízio do plantão à frente (60 dias por padrão) e avisa o Escalations.

## Dados

Tabelas `glpi_plugin_datacenter360_{analysts,escala,ferias,plantao}`. Na instalação: analistas a partir de `trackingtime → users` do config do painel, escala desde 01/06/2026
e plantão da planilha (`tools/plantao_planilha.json`, gerado por `tools/importar_planilha_plantao.py`). O rodízio do plantão depois de 03/2026 é **projeção**: confirmar.

Armadilha: `Menu` não declara `$rightname` (no GLPI 11 é sem tipo e no 12 é `string`; cada versão recusa a outra). O direito vem da constante `Menu::RIGHT`.

## Escala v2 (1.4.4)
- **Duas visões** em `Escala do NOC`: Calendário (cartões por dia com avatar, nome e horário do turno) e Grade por analista (linhas = analistas, colunas = dias, férias hachuradas, linha de cobertura).
- **Analistas e horários** (`Configurações`): nome, função, usuário GLPI, entrada/saída próprias, cor, e-mail, telefone. Horário em branco = padrão do turno.
- **Feriados** (`src/Feriados.php`): importa nacionais + Carnaval, Sexta Santa, Páscoa e Corpus Christi (calculados), com opção São Paulo; cadastro manual e remoção (só quem coordena). Aparecem em destaque nos dias e, no plantão, feriado em dia útil vale 24 h como fim de semana.

## Tipo de escala por analista (1.4.4)
Em Configurações cada analista é **12x36** (entra no rodízio dos turnos de 12 h) ou **8x5** (horário comercial, só nos dias da semana marcados; padrão 08:00–17:00, ajustável por analista). O 8x5 não entra nas duplas do rodízio, não trabalha em feriado nem em férias aprovadas, e aparece na faixa "Comercial" da Semana, no quadro Mês, no Calendário e na gaveta do dia.

## Atualizar o plantão pela planilha (1.4.4)
Em Plantão (quem coordena) há o cartão **Atualizar o plantão pela planilha**: envie a "Plantão Suporte Clientes" (.xlsx), confira a **prévia** (período lido, períodos novos, quantos serão substituídos e quantos lançados à mão serão mantidos) e confirme. Substitui planilha e rodízio projetado a partir da primeira data lida, preserva o que foi lançado à mão e os telefones, e continua o rodízio dali. Leitura em PHP puro (`Plantao::parseXlsx`, ZipArchive + SimpleXML). A tela ganhou destaque de "de plantão agora", semana que vem, cartões por semana e equilíbrio do rodízio.

## Cobrança de chamados (1.6.0)
- Aba **Cobrança de chamados**: chamados em aberto sem acompanhamento, tarefa ou solução há mais de N dias, com ficha completa e PDF executivo.
- **Configurações → Cobrança de chamados**: dias, período de abertura e geração automática. A ação automática `datacenter360cobranca` roda de hora em hora e exige o agendador do GLPI ativo.
- **Escalations** (se ativo): na primeira execução cria a hierarquia e a regra "NOC 360: chamado sem interação" (N1 analista do turno, N2 gestor) e mostra um pop-up quando há PDF novo. Ligue os analistas aos usuários do GLPI.
- Compatível com GLPI 11 e 12. Lê o banco do próprio GLPI ou, com `glpi_mode = rest` no config do painel, a API REST (só leitura).

## Atualizar no servidor
```bash
sudo bash glpi-atualizar-plugins.sh datacenter360
```

## 1.6.1
- PDF de cobrança em **uma página** (conclusão, gráficos e chamados a cobrar); a ficha completa fica no botão **PDF detalhado**.
- Aba **Configurações** e botão "Configurar" só para o **Super-Admin** (direito de alterar a configuração do GLPI).
