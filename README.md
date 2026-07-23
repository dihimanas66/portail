# Portail Employé PHP–Odoo

Application web développée en **PHP**, intégrée à **Odoo 19** via **JSON-RPC/XML-RPC**, permettant aux employés de gérer leurs demandes RH (notes de frais, congés) directement depuis une interface web personnalisée, sans passer par l'interface native d'Odoo.

## 🎯 Objectif du projet

Ce portail sert de couche d'interface simplifiée entre les employés et le système ERP Odoo, en exploitant les modèles `hr.expense`, `hr.leave`, `ir.attachment` et `mail.message` via l'API JSON-RPC/XML-RPC d'Odoo.

## ⚙️ Stack technique

- **Backend** : PHP 8.2 (XAMPP)
- **ERP** : Odoo 19 (Python, environnement virtuel `odoo19env`)
- **Base de données** : PostgreSQL 17
- **Communication** : JSON-RPC / XML-RPC
- **Frontend** : HTML, CSS (Flexbox), JavaScript

## ✨ Fonctionnalités

- **Authentification employé** avec création automatique de comptes `res.users` (module Odoo personnalisé `employee_password`)
- **Gestion des notes de frais** (`hr.expense`) :
  - Formulaire d'ajout de dépense avec upload de justificatifs
  - Historique des dépenses par employé
  - Validation à trois niveaux (HTML, JavaScript, PHP)
- **Module Congés (Time Off)** (`hr.leave`) :
  - Soumission de demandes de congé par l'employé
  - Interface d'administration pour valider/refuser les demandes
  - Synchronisation en temps réel du statut vers la vue employé
- **Gestion des pièces jointes** via `ir.attachment`

## 🚀 Installation

### Prérequis
- XAMPP (PHP 8.2+)
- Odoo 19 installé et configuré (`localhost:8069`)
- PostgreSQL 17

### Étapes
```bash
# 1. Cloner le projet dans htdocs
git clone <votre-repo-url> portail

# 2. Placer le dossier dans XAMPP
# D:\xampp\htdocs\portail\

# 3. Lancer Apache et MySQL via le panneau XAMPP

# 4. Configurer la connexion Odoo (URL, DB, credentials) dans le fichier de config PHP

# 5. Installer le module Odoo personnalisé "employee_password"
# (copier dans le dossier addons d'Odoo puis mettre à jour la liste des apps)
```

## 📌 Points techniques notables

- Gestion des problèmes d'encodage UTF-8/BOM lors des échanges JSON-RPC
- Adaptation aux changements de l'API Odoo 19 (ex: `groups_id` → `group_ids`)
- Gestion des dépréciations de méthodes (ex: `action_confirm` remplacé par `action_validate`)

## 🔮 Évolutions prévues

- Migration progressive vers le framework **Laravel**

## 📄 Licence

Projet académique — ENSAJ, filière ITE.
