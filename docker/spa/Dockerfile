FROM node:22-alpine AS build

WORKDIR /app

COPY client/package*.json ./
RUN npm ci

COPY client/ ./
RUN npm run build-only

# КриптоПро ЭЦП Browser plug-in SDK для раздела Призма Крипто. Файл не хранится в репозитории:
# закреплённая версия 2.4.5 скачивается при сборке и проверяется по SHA-256 (тот же хэш,
# что в атрибуте integrity на странице). Если сайт недоступен или файл изменился, образ
# собирается без SDK: остальное приложение деплоится, а Крипто сообщает о недоступности SDK.
FROM node:22-alpine AS crypto-sdk

ARG CRYPTOPRO_SDK_URL=https://www.cryptopro.ru/sites/default/files/products/cades/cadesplugin_api.js
ARG CRYPTOPRO_SDK_SHA256=d54cfe9186c4b6dbe9ed73d83f289d31da7b50000b48ba3e7c278e820578086b

RUN mkdir -p /crypto-sdk \
    && if wget -q -T 30 -O /tmp/cadesplugin_api.js "$CRYPTOPRO_SDK_URL" \
        && echo "$CRYPTOPRO_SDK_SHA256  /tmp/cadesplugin_api.js" | sha256sum -c -s -; then \
        mv /tmp/cadesplugin_api.js /crypto-sdk/cadesplugin_api.js; \
        echo "CryptoPro SDK 2.4.5: SHA-256 verified"; \
    else \
        rm -f /tmp/cadesplugin_api.js; \
        echo "WARNING: CryptoPro SDK was not added: download failed or SHA-256 differs from 2.4.5" >&2; \
    fi

FROM nginx:alpine

COPY docker/spa/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=build /app/dist /usr/share/nginx/html
COPY --from=crypto-sdk /crypto-sdk/ /usr/share/nginx/html/crypto-sdk/

EXPOSE 80

CMD ["nginx", "-g", "daemon off;"]
