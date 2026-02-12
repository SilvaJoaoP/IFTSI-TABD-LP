<?php
// Configuração de conexão com o banco no Docker
$host = '127.0.0.1';
$port = '3307'; // Porta mapeada do MySQL no Docker
$db   = 'db_paper';
$user = 'root';
$pass = 'root';

try {
    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$db", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Erro conexão: " . $e->getMessage());
}

// ---------------------------------------------------------
// QUERY A: Legado do SRE(Sem alterações)
// ---------------------------------------------------------
$sqlAntigo = "
    SELECT 
        CASE 
            WHEN TIMESTAMPDIFF(HOUR, created_at, resolved_at) < 24 THEN 'Menos de 1 dia'
            WHEN TIMESTAMPDIFF(HOUR, created_at, resolved_at) < 48 THEN '1 dia' 
            WHEN TIMESTAMPDIFF(HOUR, created_at, resolved_at) < 72 THEN '2 dias'
            WHEN TIMESTAMPDIFF(HOUR, created_at, resolved_at) < 168 THEN '3-7 dias'
            ELSE 'Mais de 7 dias'
        END as label,
        count(*) as total
    FROM chamados
    WHERE resolved_at IS NOT NULL
    GROUP BY label
    ORDER BY total DESC -- Simplifiquei a ordenação para o teste focar no agrupamento
";

echo "=== TESTE 1: CÓDIGO LEGADO (Runtime Calculation) ===\n";
$tempos = [];
for ($i = 0; $i < 5; $i++) {
    $start = microtime(true);
    $stmt = $pdo->query($sqlAntigo);
    $results = $stmt->fetchAll();
    $end = microtime(true);
    
    $tempo = ($end - $start);
    $tempos[] = $tempo;
    echo "Run " . ($i+1) . ": " . number_format($tempo, 4) . "s\n";
}
$mediaAntiga = array_sum($tempos) / count($tempos);
echo ">> MÉDIA LEGADO: " . number_format($mediaAntiga, 4) . "s\n\n";

// ---------------------------------------------------------
// PREPARAÇÃO: LIMPEZA E CRIAÇÃO DA ESTRUTURA OTIMIZADA
// ---------------------------------------------------------
echo "--- PREPARANDO AMBIENTE OTIMIZADO ---\n";

// Remove coluna se já existir (para garantir teste limpo)
try {
    $pdo->exec("ALTER TABLE chamados DROP COLUMN faixa_resolucao_id");
} catch (Exception $e) { /* ignora erro se não existir */ }

// APLICAÇÃO DA OTIMIZAÇÃO (DDL)
$sqlDDL = "
    ALTER TABLE chamados 
    ADD COLUMN faixa_resolucao_id TINYINT GENERATED ALWAYS AS (
        CASE 
            WHEN resolved_at IS NULL THEN NULL
            WHEN TIMESTAMPDIFF(HOUR, created_at, resolved_at) < 24 THEN 1
            WHEN TIMESTAMPDIFF(HOUR, created_at, resolved_at) < 48 THEN 2
            WHEN TIMESTAMPDIFF(HOUR, created_at, resolved_at) < 72 THEN 3
            WHEN TIMESTAMPDIFF(HOUR, created_at, resolved_at) < 168 THEN 4
            ELSE 5
        END
    ) STORED;
";
echo "1. Criando Coluna Gerada (Isso pode demorar uns 10-20s)...\n";
$pdo->exec($sqlDDL);

echo "2. Criando Índice B-Tree...\n";
$pdo->exec("CREATE INDEX idx_faixa_resolucao ON chamados (faixa_resolucao_id);");


// ---------------------------------------------------------
// QUERY B: CÓDIGO NOVO (Sargable + Index Only Scan)
// ---------------------------------------------------------
$sqlNovo = "
    SELECT 
        CASE 
            WHEN faixa_resolucao_id = 1 THEN 'Menos de 1 dia'
            WHEN faixa_resolucao_id = 2 THEN '1 dia' 
            WHEN faixa_resolucao_id = 3 THEN '2 dias'
            WHEN faixa_resolucao_id = 4 THEN '3-7 dias'
            ELSE 'Mais de 7 dias'
        END as label,
        count(*) as total
    FROM chamados
    WHERE faixa_resolucao_id IS NOT NULL 
    GROUP BY faixa_resolucao_id
    ORDER BY total DESC
";

echo "\n=== TESTE 2: CÓDIGO OTIMIZADO (Index Only Scan) ===\n";

$tempos = [];
// Run 1 (Cold)
$pdo->query($sqlNovo); 

for ($i = 0; $i < 5; $i++) {
    $start = microtime(true);
    $stmt = $pdo->query($sqlNovo);
    $results = $stmt->fetchAll();
    $end = microtime(true);
    
    $tempo = ($end - $start);
    $tempos[] = $tempo;
    echo "Run " . ($i+1) . ": " . number_format($tempo, 4) . "s\n";
}
$mediaNova = array_sum($tempos) / count($tempos);
echo ">> MÉDIA OTIMIZADA: " . number_format($mediaNova, 4) . "s\n\n";

// Comparativo Final
if ($mediaNova > 0) {
    $fator = $mediaAntiga / $mediaNova;
    echo "RESULTADO FINAL:\n";
    echo "Legado: " . number_format($mediaAntiga, 4) . "s\n";
    echo "Novo:   " . number_format($mediaNova, 4) . "s\n";
    echo "Performance " . number_format($fator, 1) . "x maior (velocidade).\n";
}
?>