<?php
// Configuração de conexão com o banco no Docker
$host = '127.0.0.1';
$port = '3307'; // Porta mapeada do MySQL no Docker
$db   = 'db_paper';
$user = 'root';
$pass = 'root';

echo "--- INICIANDO SETUP DO LABORATÓRIO (CORRIGIDO) ---\n";

try {
    $pdo = new PDO("mysql:host=$host;port=$port", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    // Cria database se não existir
    $pdo->exec("CREATE DATABASE IF NOT EXISTS $db");
    $pdo->exec("USE $db");

    // 1. Criar Tabela
    echo "1. Recriando tabela 'chamados'...\n";
    $sql = "
        DROP TABLE IF EXISTS chamados;
        CREATE TABLE chamados (
            id INT AUTO_INCREMENT PRIMARY KEY,
            created_at DATETIME NOT NULL,
            resolved_at DATETIME NULL,
            finalizado_por VARCHAR(100) NULL,
            descricao TEXT,
            INDEX idx_created (created_at)
        ) ENGINE=InnoDB;
    ";
    $pdo->exec($sql);

    // 2. Gerar Dados (CSV)
    echo "2. Gerando CSV de dados massivos...\n";
    $arquivoCsv = __DIR__ . '/dados_massivos.csv';
    $handle = fopen($arquivoCsv, 'w');
    
    $totalLinhas = 1000000;
    
    for ($i = 1; $i <= $totalLinhas; $i++) {
        $timestampCriacao = mt_rand(strtotime('2024-01-01'), strtotime('2025-12-31'));
        $dtCriacao = date('Y-m-d H:i:s', $timestampCriacao);
        
        if (mt_rand(1, 100) <= 80) {
            $segundosAdicionais = mt_rand(3600, 864000); 
            $dtResolucao = date('Y-m-d H:i:s', $timestampCriacao + $segundosAdicionais);
            $valResolved = $dtResolucao; // Para o CSV
        } else {
            $dtResolucao = 'NULL'; 
            $valResolved = 'NULL';
        }
        
        $finalizadoPor = 'Técnico ' . mt_rand(1, 50);
        $descricao = 'Descrição genérica do problema simulado para o paper.';

        fputcsv($handle, [$i, $dtCriacao, $valResolved, $finalizadoPor, $descricao], ",", "\"", "\\");
        
        if ($i % 200000 == 0) echo "   ... geradas $i linhas no CSV\n";
    }
    fclose($handle);

    // 3. Inserção via Batch INSERT
    echo "3. Inserindo dados no MySQL em lotes...\n";
    
    // Otimizações de performance para o Insert
    $pdo->exec("SET autocommit=0;");
    $pdo->exec("SET unique_checks=0;");
    $pdo->exec("SET foreign_key_checks=0;");

    $handle = fopen($arquivoCsv, 'r');
    $batchSize = 2000; 
    $values = [];
    $count = 0;
    
    $sqlBase = "INSERT INTO chamados (id, created_at, resolved_at, finalizado_por, descricao) VALUES ";

    while (($data = fgetcsv($handle, 0, ",", "\"", "\\")) !== FALSE) {
        
        // Tratamento do NULL
        $valResolved = ($data[2] === 'NULL') ? "NULL" : "'{$data[2]}'";
        
        // Monta a string de valores
        $values[] = "({$data[0]}, '{$data[1]}', $valResolved, '{$data[3]}', '{$data[4]}')";
        
        $count++;

        if (count($values) >= $batchSize) {
            $stmt = $pdo->prepare($sqlBase . implode(',', $values));
            $stmt->execute();
            $pdo->commit(); 
            $values = []; 
            
            // Imprime progresso na mesma linha (\r)
            if ($count % 50000 == 0) echo "   ... inseridos $count registros\r";
        }
    }

    // Inserir o restante
    if (!empty($values)) {
        $pdo->exec($sqlBase . implode(',', $values));
        $pdo->commit();
    }
    
    fclose($handle);

    // Reativar verificações
    $pdo->exec("SET unique_checks=1;");
    $pdo->exec("SET foreign_key_checks=1;");
    $pdo->exec("COMMIT;");
    
    echo "\n--- SUCESSO! 1 Milhão de Registros Inseridos ---\n";
    unlink($arquivoCsv); // Limpa o arquivo

} catch (PDOException $e) {
    echo "\n[ERRO CRÍTICO]: " . $e->getMessage() . "\n";
}
?>