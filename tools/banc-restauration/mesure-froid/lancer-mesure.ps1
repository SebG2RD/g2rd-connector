<#
.SYNOPSIS
  Orchestre la mesure de la bascule à froid sur l'arbre de substitution (volumes et conteneurs jetables, noms g2rd-mesure-froid-*).
.DESCRIPTION
  Actions : Preparer (réseau, base de l'ancre, volumes), Passage (un passage froid ou chaud), Vider (cache du noyau de la VM), Retirer.
  Le cache du noyau de la VM Docker (pages, entrées de dossiers, inodes) est vidé par un conteneur privilégié (drop_caches) ; le cache de
  l'hôte Windows ne peut PAS l'être d'ici : voir mesure-bascule.md pour la portée réelle.
#>
param(
	[Parameter(Mandatory)][ValidateSet('Preparer', 'Passage', 'Debit', 'DebitClasses', 'Vider', 'Retirer')][string]$Action,
	[ValidateSet('A', 'B', 'W')][string]$Type = 'A',
	[ValidateSet('froid', 'chaud')][string]$Etat = 'froid',
	[string]$Etiquette = '',
	[int]$WalkMs = 0
)
$ErrorActionPreference = 'Stop'
$ici = $PSScriptRoot
$connecteur = (Resolve-Path (Join-Path $ici '..\..\..')).Path
$sortie = Join-Path $ici '..\sortie'
New-Item -ItemType Directory -Force $sortie | Out-Null
$sortie = (Resolve-Path $sortie).Path
$mdp = (Get-Content (Join-Path $env:TEMP 'g2rd-mesure-froid-mdp.txt') -ErrorAction SilentlyContinue)

function Vider-Cache { docker run --rm --privileged alpine sh -c 'sync; echo 3 > /proc/sys/vm/drop_caches' | Out-Null }

function Lancer-Mesure([string[]]$argsPhp, [bool]$avecBase = $true) {
	$e = @('-e', 'G2RD_MESURE_FROID=1')
	if ($avecBase) { $e += @('-e', 'MESURE_DB_HOST=g2rd-mesure-froid-db', '-e', "MESURE_DB_PASSWORD=$mdp") }
	docker run --rm --user 0 --memory 1500m --network g2rd-mesure-froid-net @e `
		-v g2rd-mesure-froid-arbre:/arbre -v "${connecteur}:/connector:ro" -v "${ici}:/mesure:ro" -v "${sortie}:/out" `
		wordpress:cli-php8.1 php -d memory_limit=1024M /mesure/mesure-bascule.php @argsPhp
}

switch ($Action) {
	'Preparer' {
		docker network create g2rd-mesure-froid-net 2>$null | Out-Null
		docker volume create g2rd-mesure-froid-db | Out-Null
		$mdp = -join ((48..57 + 97..122) | Get-Random -Count 20 | ForEach-Object { [char]$_ })
		Set-Content (Join-Path $env:TEMP 'g2rd-mesure-froid-mdp.txt') $mdp -NoNewline
		docker run -d --name g2rd-mesure-froid-db --memory 512m --network g2rd-mesure-froid-net -e MARIADB_ROOT_PASSWORD=$mdp -e MARIADB_USER=mesure -e MARIADB_PASSWORD=$mdp -e MARIADB_DATABASE=mesure -v g2rd-mesure-froid-db:/var/lib/mysql mariadb:10.6 | Out-Null
	}
	'Vider' { Vider-Cache }
	'Passage' {
		if ($Etat -eq 'froid') { Vider-Cache }
		$ligne = Lancer-Mesure @('passage', $Type, "$Etat-$Etiquette", "$WalkMs")
		$ligne | Where-Object { $_ -like '{*' } | Add-Content (Join-Path $sortie 'mesure-froid.jsonl')
		$ligne
	}
	'DebitClasses' {
		if ($Etat -eq 'froid') { Vider-Cache }
		$ligne = Lancer-Mesure @('debit-classes', "$Etat-$Etiquette") $false
		$ligne | Where-Object { $_ -like '{*' } | Add-Content (Join-Path $sortie 'mesure-froid.jsonl')
		$ligne
	}
	'Debit' {
		if ($Etat -eq 'froid') { Vider-Cache }
		$ligne = Lancer-Mesure @('debit', "$Etat-$Etiquette") $false
		$ligne | Where-Object { $_ -like '{*' } | Add-Content (Join-Path $sortie 'mesure-froid.jsonl')
		$ligne
	}
	'Retirer' {
		# Seulement NOS ressources jetables.
		docker rm -f g2rd-mesure-froid-db 2>$null | Out-Null
		docker volume rm g2rd-mesure-froid-db g2rd-mesure-froid-arbre 2>$null | Out-Null
		docker network rm g2rd-mesure-froid-net 2>$null | Out-Null
	}
}
