# Export complet (plugin SPIP)

Sauvegarde **toute la base de données** et **tous les fichiers** d'un site SPIP 4 depuis l'espace privé, sans FTP ni accès MySQL. Le travail avance par petites étapes de quelques secondes, reprend tout seul après une coupure du serveur, et produit :

- `base.sql.gz` : la base (ou un fichier par table, en option) ;
- `autres.zip` : tout le site sauf IMG (dossiers vides inclus, avec un fichier `.ok`) ;
- `IMG.zip` : les documents, découpé en `IMG-1.zip`, `IMG-2.zip`… au-delà de la taille choisie ;
- `LISEZMOI.txt` : récapitulatif et marche à suivre pour la restauration.

Les fichiers de plus de 4 Go (limite du format ZIP) sont proposés à part au téléchargement. Réservé aux webmestres.

## Installation sans FTP

Dans l'espace privé : **Configuration → Gestion des plugins → Ajouter des plugins**, puis coller cette adresse dans le champ de téléchargement d'un plugin par son URL :

```
https://github.com/LaLettre/spip-exportcomplet/archive/refs/heads/exportcomplet.zip
```

Laisser la destination vide (ou `exportcomplet`), valider, puis activer « Export complet ». La page se trouve dans **Maintenance → Export complet du site**.

Compatible SPIP 4.0 à 4.4, PHP 8.0 et plus, MySQL/MariaDB. Licence GPL 3.
