#!/bin/zsh
exec env -u HTTP_PROXY -u HTTPS_PROXY -u http_proxy -u https_proxy \
  NO_PROXY=127.0.0.1,localhost no_proxy=127.0.0.1,localhost \
  /Users/weline/.workbuddy-ai/binaries/node/versions/22.22.2-3/bin/node "$@"
