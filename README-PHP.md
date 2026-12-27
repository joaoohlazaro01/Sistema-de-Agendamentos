# Sistema de agendamentos — Ateliê da Gaby

Aplicação PHP para clientes se cadastrarem, entrarem na conta e agendarem serviços; a conta administrativa gerencia clientes e atendimentos.

## Executar no XAMPP

1. Inicie Apache e MySQL no painel do XAMPP.
2. No phpMyAdmin, importe `schema.sql`. O script cria o banco `nail_agendamentos` e cadastra o catálogo inicial.
3. Confira as constantes de conexão no início de `config.php`. O padrão é usuário `root`, sem senha, como em uma instalação local padrão do XAMPP.
4. Abra `http://localhost/Assistente/` (ou a URL correspondente à pasta do projeto).
5. Use **Configurar acesso administrativo** na página de login para criar o primeiro admin, escolhendo uma senha própria. Esse link desaparece depois da criação do primeiro admin.
6. Clientes podem criar suas contas pelo link **Cadastre-se** na página de login.

## Recuperação de senha por e-mail

1. Instale as dependências na pasta do projeto com `composer install`.
2. Copie `mail.config.example.php` para `mail.config.local.php` e informe host, usuário, senha SMTP e endereço remetente. Para Gmail, use uma senha de app; não use a senha normal da conta. O arquivo local é ignorado pelo Git para não versionar credenciais.
3. A porta padrão é `587` com STARTTLS; a porta `465` usa TLS implícito. Também é possível configurar os mesmos valores por variáveis de ambiente `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` e `MAIL_FROM_NAME`.
4. Na tela de login, clique em **Esqueceu a senha?**. O código tem 6 dígitos, expira em 10 minutos, só pode ser usado uma vez e permite até 5 tentativas. São permitidos no máximo 3 envios por hora, com intervalo de 60 segundos.

O sistema apresenta a mesma confirmação para e-mails cadastrados e não cadastrados. Os códigos ficam armazenados somente como hash.

## Serviços e agenda

O catálogo inicial inclui preços e tempos-base informados. A agenda aceita horários de segunda a sábado, das 9h às 18h, em intervalos de 30 minutos; o horário final respeita a duração do serviço. Reservas confirmadas não podem se sobrepor. A data pode ser escolhida nos próximos 60 dias.

Na área da cliente, a seção **Trabalhos realizados** apresenta fotos de exemplos dos serviços e uma breve descrição. As imagens ficam na pasta `img/`.

O campo de preferências permite à cliente descrever a nail art desejada. Os tempos exibidos são estimativas e podem variar conforme a escolha. Cancelamentos liberam o horário novamente.

As preferências informadas pela cliente também aparecem na coluna **Preferências de nail art** da agenda administrativa.

No cadastro do banco já existente, a nova tabela de funcionamento é criada automaticamente ao abrir a aplicação, preservando os horários que o admin já tiver configurado. A cliente escolhe o serviço, clica em um dia no calendário e então vê os horários livres daquele dia. O admin pode definir dias abertos e horários de início e término na aba **Horários** do painel. Alterar o funcionamento não cancela reservas existentes.

O painel administrativo também apresenta faturamento estimado dos atendimentos concluídos no mês e nos últimos seis meses, próximos agendamentos, total de clientes e serviços mais procurados. O cálculo usa o preço atual do catálogo; alterações de preço não ficam registradas no histórico.

Para publicar o sistema, altere as credenciais e restrinja o acesso ao phpMyAdmin e aos arquivos de configuração; o padrão local de conexão não é indicado para um servidor público.
