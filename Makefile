up:
	docker compose up -d --build

down:
	docker compose down

restart:
	docker compose down && docker compose up -d --build

sh:
	docker compose exec app bash

migrate:
	docker compose exec app php artisan migrate

queue:
	docker compose exec app php artisan queue:work --tries=1

logs:
	docker compose logs -f
