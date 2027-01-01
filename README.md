# Конто КРСТЕ

Сметководствен софтвер за нашата фирма, што го води ТИА Конто.
Документите ги влече од ЕРП-от „Управник КРСТЕ“; се работи од локална
Windows апликација преку `/api/v1`.

- План и одлуки: [../SMETKOVODSTVO-PLAN.md](../SMETKOVODSTVO-PLAN.md)
- Договор за API-то: [API.md](API.md)
- Упатство за работа врз кодот: [CLAUDE.md](CLAUDE.md)

- Прием од ЕРП-от: [KONEKTOR.md](KONEKTOR.md)

## Сервер

`https://konto.krste.mk` на Netcup (старата `smetkovodstvo.krste.mk` е истиот сервер и останува), се ажурира сам од `main` (~2 минути). По промена во базата:
најава на почетната страница → „Мигрирај“. Нова верзија на програмата качува `lokalna-app/build.py` со `PAKETI_KLUC`
од локалниот `.env`; серверот го знае само отпечатокот на клучот (`config/paketi.php`).

## Програмата

Се презема од почетната страница по најава: распакувај ја папката (на пр. `C:\KontoKrste`) и пушти
`KontoKrste.exe`. Понатаму се ажурира сама.

## Локално

```
python lokalna-app/main.py   # апликацијата
python lokalna-app/build.py  # нова верзија
composer install            # само ако vendor/ фали — инаку е во git
php artisan migrate
php artisan serve --port=8010
php artisan test
```
