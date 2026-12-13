#!/usr/bin/env bash
set -euo pipefail
MODE=${1:-}
case "$MODE" in ''|--check) ;; *) echo 'Usage: bash bf-scenarios-ka-copy-upload.sh [--check]' >&2; exit 2;; esac
STAGE=$(mktemp -d /private/tmp/bf-scenarios-ka-copy.XXXXXXXX)
trap 'rm -rf "$STAGE"' EXIT
python3 - "$STAGE" <<'EXTRACT'
import base64,io,pathlib,sys,zipfile
root=pathlib.Path(sys.argv[1])
with zipfile.ZipFile(io.BytesIO(base64.b64decode('UEsDBBQAAAAIAIQ0jV2a5d2rMAYAAIINAAAJAAAAZGVwbG95LnB5rVfLkhs1FN3PV4jFoO5Kuz1UFgG7ehGoAVJFUq4kGwhTLrlbtoW7pUZSj8dr/wDvNxRQsIC/8p9wrtQe22EoWLCIR311n9I99yiqaY31zLisFX5Zq1nWrqvMysx1s9aaUjqXuY3LvGzauapl5lUjzx5OJkWvn0/wN+HD9XpN/6wxfjibN8KupHdCi3rjVeny0jQ8HU/enRRR1Ul7Le2wXbbD1+8PZ0rTko8fPXkEBenLuJPfH5a1GpSd86YhUa604mdPLyfvPXzr8vHlk+fPihcJ323/2G2/3G2/2G1/YLvtZ7vtJ1iFBUSfsvD9Mws6tNptf99tvw+bkHwd978Pv7/g45fd9s/obK9OXiDn2f8d6qeg8mOw/yEsvjpESzMqDSrfhM1vd9vvwpoMvw3K0PwtiP4MvzHlX/ceetXP9w5i5G+C8Sf7cn462v3/I6RXZ5WcM/RKuUy8vPHp6IzNjWUziV+ZibmXlinNjq8UKkzNGamjbzrtk6idFsVrI5IWYcvKthalTI5dZa+lMJb1P5hfMKGr451gFPyWRnulOxnMnRxZoZxkT6GEhr+01tiEX960svSyYu9IYxdKaOak9lKXkjXKOaUXDKUhLymgNWbasHIp9EI61ohKcuRmpe+sDimEk7GdToRdODoXK11X++KAvHy/m5XrqgDoslD9c9sBn74y3Yny5NHkksTS2r+JqQhSf+MCOeBwYqg8ZlOa6u563zJNQwc2F0B+NWL8HiXz4uLqHh8zK9YMLtvOM9e1LTw6WR2V2IeIeYZaBUCsyoQGR1YJL5CsiA1RZVo0stgPmbxZOVon8DpXNwXPV2JQmnYz4FmlbBg9eSssDh/xvN1Qx6yVX2KO5fPKtFIn8MnXM54y4ZjzVopmFP/ka6u8TCiBdNyL5nXnlkk6JnO30WWylyMZbZKUmgp75dKsdUKphtRR27RT1e16oargolw2pjpVg0C+emEePHgQNPatG3SoGgSYKwzLetM3P5RClfJGOe+CYjqCsNO10qv4HQ61EUondIgw4oNBuZTlihOiMLVzXNc1OXSiaWtZ8A81zz8yMIiI+FckUt0C9wqGiBCOv9FdCtwcPEb7/+KwtQrIA5hE6Zlfm8Ha2CNIhRAM5KDmqgcRWrnqSq+MZoCplnFJkMpBKrHfzvpTW0gvcSlJ+kpxcWdT4yv2iusqE/u1NqIqnhgt42zqtPKU+AsOxhnM22bw+v2cCEuVEjMTQhATyW+FV+GQcdeyIMi+4Dh8NHDpa+g7dA3PyGnGBy0E7yHcM1LmveAhCrqWJ6LLG1lCYD2/SmNHHMwKyhdYC7dMgjDVjr0UIqxf0gBLg2uPhKiVo5SDJB31h3FaQRTGGq7GM0Bj1U8RkjPlGB1eiPHSq4CYHJTt82p4OEue5spNCVvJUcB/0L2NfnVHyDsvGI8MhqrY25PHaB6PK+303cOYkqWxOkQMZzqLeTm8VnLthh1u1g1dKbWwyrjhSuSzmvqNXikhkYBOlOE2TUBkSqdJ4fYbsb4TKUWpryGlfVQi6JKm3iTI4bCZ/kfuoUwPBVI9EXlFH0tU09nGS4e5FrBYRPBGpbySNPYRLZc6rsbUAtGYVklkit5nEVyMeuy+aYCf20RKY23EpGMYykzUFHyDroKfGsxxjFKaYY1wq+TCXGAaImlRrrr2Kd6N8Srw1LNiIYeibYcV5qTZNJjzg6jm+PigD5oAGySRCFykxTAvp2YVvm69nz5Wj2imOqGZ2/se3PLNPboCnIed0yLh5++fN+fV8/N3zx+fP/uAB2LNF03YTNN7PI8MdUiSuCOJn0N+0kZpZKL+kvo3ynh/wsGCKBexe/s0Czy1L62spbAADiYOtStNjg4/eF3TElQJIGBR8gyv6oxjlig8yLFHjTMK1kFRmwFCSivCFRLOekY95uv4ugqE3adIgy44STOpq4Lz4+yOdCJi71I6Y/KmlK1nbwonL8MSCbwcuaeTGPoQdHzkexwAc7Znlkf7vmNG1xvml5JoBqPj4066EwgF5jlq3xxThShmrhadFSTK2Erivz94p9USf2CwwmQgVAMC4LcWrUoWeAX6fr6g3U+qBIimUyLs6RSEOZ0SY0+nfBSZ++wvUEsBAhQDFAAAAAgAhDSNXZrl3aswBgAAgg0AAAkAAAAAAAAAAAAAAIABAAAAAGRlcGxveS5weVBLBQYAAAAAAQABADcAAABXBgAAAAA='))) as archive:archive.extractall(root)
EXTRACT
python3 -I "$STAGE/deploy.py" --check
if [ "$MODE" = --check ]; then exit 0; fi
TARGET=hemali@138.68.179.136
UPLOAD=$(ssh "$TARGET" 'umask 077; mktemp -d /home/hemali/bf-scenarios-ka-copy.XXXXXXXX')
[[ "$UPLOAD" =~ ^/home/hemali/bf-scenarios-ka-copy\.[A-Za-z0-9]+$ ]] || exit 1
rsync -av "$STAGE/" "$TARGET:$UPLOAD/"
ssh -t "$TARGET" "sudo flock -n /run/lock/bf-auto-retention.lock python3 -I '$UPLOAD/deploy.py'" 2>&1 | tee /private/tmp/bf-scenarios-ka-copy-upload-result.log
