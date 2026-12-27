<#
  Résume sortie/mesure-froid.jsonl : une ligne par (mode, état), moyenne / min / max des durées sur les passages.
#>
$f = Join-Path $PSScriptRoot '..\sortie\mesure-froid.jsonl'
$rows = Get-Content $f | ForEach-Object { $_ | ConvertFrom-Json }
function Stat($v) { $v = @($v | Sort-Object); '{0:N1} [{1:N1} - {2:N1}] (n={3})' -f (($v | Measure-Object -Average).Average), $v[0], $v[-1], $v.Count }
foreach ($g in ($rows | Group-Object { $_.mode + ' ' + ($_.etiquette -replace '-c\d+$', '') })) {
	$r = $g.Group
	"== $($g.Name)"
	if ($r[0].mode -eq 'debit-classes') { $r[0].classes.PSObject.Properties | ForEach-Object { $n = $_.Name; '  {0,-12} {1:N2} ms/fichier  {2:N0} Mio/s' -f $n, ($r | ForEach-Object { $_.classes.$n.ms_par_fichier } | Measure-Object -Average).Average, ($r | ForEach-Object { $_.classes.$n.Mio_par_s } | Measure-Object -Average).Average } }
	elseif ($r[0].mode -eq 'W') { '  parcours ms : ' + (Stat ($r | % ms)) }
	elseif ($r[0].mode -eq 'debit') { '  1er passage Mio/s : ' + (Stat ($r | % { $_.passage1.Mio_par_s })); '  2e passage  Mio/s : ' + (Stat ($r | % { $_.passage2.Mio_par_s })) }
	else {
		'  total ms      : ' + (Stat ($r | % total_ms))
		'  aside ms      : ' + (Stat ($r | % { $_.phases.aside.total_ms }))
		'  place ms      : ' + (Stat ($r | % { $_.phases.place.total_ms }))
		'  journal ms    : ' + (Stat ($r | % { $_.phases.aside.journal + $_.phases.place.journal }))
		'  ancre ms      : ' + (Stat ($r | % { $_.phases.aside.ancre + $_.phases.place.ancre }))
		'  deplacem. ms  : ' + (Stat ($r | % { $_.phases.aside.application + $_.phases.place.application }))
		'  hachage ms    : ' + (Stat ($r | % { $_.phases.place.hash }))
		'  rename_us     : ' + (Stat ($r | % rename_us)) + '  hash Mio/s : ' + (Stat ($r | % hash_Mio_par_s))
		'  estimation ms : ' + (Stat ($r | % estimation_ms)) + '  avec hachage : ' + (Stat ($r | % estimation_avec_hachage_ms))
		'  cache Mio debut : ' + (Stat ($r | % cached_mb_debut))
	}
}
