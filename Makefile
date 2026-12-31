.PHONY: up up-full down build shell test migrate doctor context prod

up:
	docker compose up --build

up-full:
	docker compose --profile full up --build

down:
	docker compose --profile full down

build:
	docker compose build

shell:
	docker compose exec app sh

test:
	php zen test

migrate:
	php zen migrate

doctor:
	php zen doctor

context:
	php zen ai:context --save

prod:
	docker compose -f docker-compose.prod.yml up -d --build
