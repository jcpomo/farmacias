# Gesfar API

API de Gesfar (Laravel 12, PHP 8.4): SaaS multi-cliente para farmacias independientes.

La documentación del proyecto (comandos, reglas de arquitectura y convenciones) está en el [`CLAUDE.md`](../CLAUDE.md) de la raíz del repositorio, y el diseño completo en `docs/superpowers/specs/`.

## Puesta en marcha

```bash
composer setup   # instala dependencias, crea .env, migra y sincroniza permisos
composer dev     # php artisan serve en http://localhost:8000
composer test    # Pest contra la BD gesfar_test
```
