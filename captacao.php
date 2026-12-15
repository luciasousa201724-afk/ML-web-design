<?php
declare(strict_types=1);

const CONSENTIMENTO = 'Autorizo a ML Marketing Digital a entrar em contato comigo por e-mail para fins comerciais.';
const SERVICOS = ['Criação de site', 'Gestão de redes sociais', 'Tráfego pago', 'Identidade visual', 'Outro / quero orientação'];

function responder(int $codigo, array $dados): never {
    http_response_code($codigo);
    echo json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function campo(string $nome, int $maximo): string {
    $valor = $_POST[$nome] ?? null;
    if (!is_string($valor) || !preg_match('//u', $valor) || preg_match('/[\x00-\x1F\x7F]/', $valor)) {
        throw new InvalidArgumentException();
    }
    $valor = trim($valor);
    if ($valor === '' || strlen($valor) > $maximo) {
        throw new InvalidArgumentException();
    }
    return $valor;
}

function chamarPlanilhas(string $url, string $token, ?array $dados = null): array {
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
    ]);
    if ($dados !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($dados, JSON_THROW_ON_ERROR));
    }
    $resposta = curl_exec($curl);
    if (!is_string($resposta) || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
        throw new RuntimeException('Falha de comunicação com o Google Planilhas.');
    }
    return json_decode($resposta, true, flags: JSON_THROW_ON_ERROR);
}

function salvarIndice(string $caminho, array $indice): void {
    $temporario = tempnam(dirname($caminho), 'captacao-');
    if ($temporario === false) {
        throw new RuntimeException('Índice de cadastros indisponível.');
    }
    try {
        $dados = json_encode($indice, JSON_THROW_ON_ERROR);
        if (file_put_contents($temporario, $dados) !== strlen($dados) || !rename($temporario, $caminho)) {
            throw new RuntimeException('Falha ao atualizar o índice de cadastros.');
        }
    } finally {
        if (is_file($temporario)) {
            unlink($temporario);
        }
    }
}

function registrar(string $privado, array $config, array $linha): bool {
    $arquivo = fopen($privado . '/captacao.lock', 'c');
    if ($arquivo === false || !flock($arquivo, LOCK_EX)) {
        throw new RuntimeException('Não foi possível obter o bloqueio.');
    }
    try {
        $idPlanilha = $config['planilha_producao'] ?? '';
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $idPlanilha)) {
            throw new RuntimeException('ID de planilha de produção inválido.');
        }
        $agora = time();
        $indiceArquivo = $privado . '/cadastros-24h.json';
        $indice = [];
        if (is_file($indiceArquivo)) {
            $conteudo = file_get_contents($indiceArquivo);
            if ($conteudo === false) {
                throw new RuntimeException('Índice de cadastros indisponível.');
            }
            $indice = json_decode($conteudo, true, flags: JSON_THROW_ON_ERROR);
        }
        $indice = array_filter($indice, static fn (array $entrada): bool => $entrada['expira'] > $agora);
        $campos = array_slice($linha, 2, 8);
        $campos[2] = strtolower($campos[2]);
        $campos[3] = preg_replace('/\D/', '', $campos[3]);
        $chave = hash_hmac(
            'sha256',
            json_encode([$idPlanilha, $linha[14], $campos], JSON_THROW_ON_ERROR),
            $config['segredo_formulario']
        );
        $idRecebido = $linha[0];
        $entrada = $indice[$chave] ?? null;
        if ($entrada !== null && $entrada['confirmado']) {
            return $entrada['id'] !== $idRecebido;
        }
        foreach ($indice as $assinatura => $item) {
            if ($assinatura !== $chave && $item['id'] === $idRecebido) {
                throw new DomainException('Protocolo já associado a outros dados.');
            }
        }

        require $privado . '/vendor/autoload.php';
        $credencial = new Google\Auth\Credentials\ServiceAccountCredentials(
            ['https://www.googleapis.com/auth/spreadsheets'],
            $privado . '/credencial-google.json'
        );
        $token = $credencial->fetchAuthToken()['access_token'] ?? '';
        if ($token === '') {
            throw new RuntimeException('Falha na autorização.');
        }
        $planilha = 'https://sheets.googleapis.com/v4/spreadsheets/' . $idPlanilha;
        $meta = chamarPlanilhas($planilha . '?fields=properties%28title%29', $token);
        if (($meta['properties']['title'] ?? '') !== 'ML - Captação de Clientes') {
            throw new RuntimeException('Destino de produção incompatível.');
        }
        $base = $planilha . '/values/';
        $aba = chamarPlanilhas($base . rawurlencode('Interessados!A1:O1'), $token);
        $cabecalho = ['id_consentimento', 'data_hora_utc', 'responsavel', 'empresa', 'email', 'whatsapp',
            'segmento', 'possui_site', 'servico', 'autorizacao_email', 'texto_consentimento',
            'fonte', 'situacao_site', 'ambiente', 'versao_consentimento'];
        if (($aba['values'][0] ?? []) !== $cabecalho) {
            throw new RuntimeException('Cabeçalho de produção incompatível.');
        }
        $ids = chamarPlanilhas($base . rawurlencode('Interessados!A2:A'), $token);
        if ($entrada !== null) {
            $linha[0] = $entrada['id'];
            $linha[1] = $entrada['data'];
        }
        $idsExistentes = array_column($ids['values'] ?? [], 0);
        if (in_array($linha[0], $idsExistentes, true)) {
            if ($entrada !== null) {
                $indice[$chave]['confirmado'] = true;
                $indice[$chave]['expira'] = $agora + 86400;
                salvarIndice($indiceArquivo, $indice);
            }
            return $linha[0] !== $idRecebido;
        }
        if ($entrada === null) {
            $indice[$chave] = [
                'id' => $idRecebido,
                'data' => $linha[1],
                'expira' => $agora + 86400,
                'confirmado' => false,
            ];
            salvarIndice($indiceArquivo, $indice);
        }
        $resultado = chamarPlanilhas($base . rawurlencode('Interessados!A:O')
            . ':append?valueInputOption=RAW&insertDataOption=INSERT_ROWS', $token, ['values' => [$linha]]);
        if (($resultado['updates']['updatedRows'] ?? 0) !== 1) {
            throw new RuntimeException('Gravação não confirmada.');
        }
        $indice[$chave]['confirmado'] = true;
        $indice[$chave]['expira'] = $agora + 86400;
        salvarIndice($indiceArquivo, $indice);
        return $linha[0] !== $idRecebido;
    } finally {
        fclose($arquivo);
    }
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
    $documento = $_SERVER['DOCUMENT_ROOT'] ?? '';
    $diretorio = getenv('CAPTACAO_PRODUCAO_PRIVADO');
    $raiz = $documento !== '' ? realpath($documento) : false;
    $privado = $diretorio ? realpath($diretorio) : false;
    if (!$raiz || !$privado || $raiz === $privado || str_starts_with($privado . DIRECTORY_SEPARATOR, $raiz . DIRECTORY_SEPARATOR)) {
        responder(503, ['erro' => 'Formulário temporariamente indisponível.']);
    }
    $config = require $privado . '/config.php';
    $segredo = $config['segredo_formulario'] ?? '';
    if (($config['ativado'] ?? false) !== true
        || ($config['origem'] ?? '') !== 'https://mldesigncuiaba.com'
        || !preg_match('/^[a-f0-9]{64}$/D', $segredo)
        || !preg_match('/^[a-zA-Z0-9_-]+$/D', $config['planilha_producao'] ?? '')) {
        responder(503, ['erro' => 'Formulário temporariamente indisponível.']);
    }
    require $privado . '/protecao.php';
    $metodo = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($metodo === 'GET') {
        if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
            responder(403, ['erro' => 'Origem não autorizada.']);
        }
        limitar($privado, $segredo, 'tokens', 20, 180);
        responder(200, emitirToken($segredo));
    }
    if ($metodo !== 'POST') {
        header('Allow: GET, POST');
        responder(405, ['erro' => 'Método não permitido.']);
    }
    if (($_SERVER['HTTP_ORIGIN'] ?? '') !== $config['origem']) {
        responder(403, ['erro' => 'Origem não autorizada.']);
    }
    $tamanho = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($tamanho < 1 || $tamanho > 4096) {
        responder(413, ['erro' => 'Tamanho de envio inválido.']);
    }
    $tipo = trim(explode(';', strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]);
    if ($tipo !== 'application/x-www-form-urlencoded') {
        responder(415, ['erro' => 'Formato de envio inválido.']);
    }
    limitar($privado, $segredo, 'envios', 6, 60);
    if (($_POST['confirmacao_site'] ?? '') !== '') {
        responder(422, ['erro' => 'Não foi possível validar a solicitação.']);
    }
    $id = campo('id', 32);
    if (!tokenValido($id, campo('token', 75), $segredo)) {
        responder(409, ['erro' => 'Sessão inválida ou expirada.']);
    }
    $email = campo('email', 254);
    $whatsapp = campo('whatsapp', 30);
    $site = campo('possuiSite', 3);
    $servico = campo('servico', 80);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)
        || !preg_match('/^\+?[0-9 ().-]+$/D', $whatsapp)
        || !preg_match('/^[1-9][0-9]{9,14}$/D', preg_replace('/\D/', '', $whatsapp))
        || !in_array($site, ['sim', 'nao'], true)
        || !in_array($servico, SERVICOS, true) || campo('consentimento', 3) !== 'sim') {
        throw new InvalidArgumentException();
    }
    $duplicado = registrar($privado, $config, [
        $id, gmdate('Y-m-d\TH:i:s\Z'), campo('responsavel', 120), campo('empresa', 150), $email,
        $whatsapp, campo('segmento', 120), $site, $servico, 'sim', CONSENTIMENTO,
        $config['origem'] . '/#analise-digital', $site === 'sim' ? 'com_site' : 'nao_confirmado',
        'producao', '1',
    ]);
    responder(200, $duplicado ? ['duplicado' => true] : ['id' => $id]);
} catch (DomainException) {
    responder(409, ['erro' => 'Inicie outro envio para usar dados diferentes.']);
} catch (InvalidArgumentException) {
    responder(422, ['erro' => 'Confira os campos do formulário e a autorização.']);
} catch (Throwable) {
    responder(503, ['erro' => 'Gravação não confirmada. Tente novamente na mesma página.']);
}
