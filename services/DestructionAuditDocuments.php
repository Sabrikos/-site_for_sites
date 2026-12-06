<?php
declare(strict_types=1);
require_once __DIR__.'/DestructionAudit.php';

/** Read-only queries and private operator configuration. No maintenance methods. */
final class DestructionAuditDocuments
{
    public function __construct(private PDO $pdo) {}

    public function runs(int $page): array
    {
        if($page<1 || $page>100000)throw new InvalidArgumentException('Invalid page');
        $offset=($page-1)*50;
        return $this->pdo->query("SELECT r.run_id,r.started_at,r.finished_at,r.status,
            (SELECT COUNT(*) FROM destruction_events e WHERE e.run_id=r.run_id) AS event_count
            FROM destruction_runs r ORDER BY r.started_at DESC,r.run_id DESC LIMIT 50 OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function document(string $runId,string $kind,string $projectRoot): string
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$runId) || !in_array($kind,['html','csv'],true))throw new InvalidArgumentException('Invalid document');
        $operator=self::operator($projectRoot);
        $documents=(new DestructionAudit($this->pdo))->documents($runId,$operator['name'],$operator['address']);
        if($documents===null)throw new DomainException('No destruction events');
        return $documents[$kind==='html'?'act_html':'journal_csv'];
    }

    private static function operator(string $projectRoot): array
    {
        $path=getenv('VEGA_AUDIT_OPERATOR_FILE');
        $real=is_string($path)?realpath($path):false;
        if(!$real || !is_file($real) || filesize($real)>4096)throw new RuntimeException('Private operator configuration unavailable');
        $normalized=strtolower(str_replace('\\','/',$real));
        foreach([$projectRoot,$_SERVER['DOCUMENT_ROOT']??''] as $root){
            if($root==='')continue;
            $root=realpath($root);
            if($root!==false && str_starts_with($normalized,rtrim(strtolower(str_replace('\\','/',$root)),'/').'/'))throw new RuntimeException('Operator file must be outside web root');
        }
        $value=json_decode((string)file_get_contents($real),true,16,JSON_THROW_ON_ERROR);
        foreach(['name','address'] as $key)if(!is_array($value)||!is_string($value[$key]??null)||trim($value[$key])===''||strlen($value[$key])>1000)throw new RuntimeException('Invalid operator configuration');
        return ['name'=>trim($value['name']),'address'=>trim($value['address'])];
    }
}
