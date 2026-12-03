#!/bin/bash
# Render the decks changed on 2 Dec 2026 (fixes) to PDF + slide JPEGs via tools/.work/render.sh, one at a time.
cd /home/administrator/Documents/hrms/hcms/docs/presentations/humiq
for n in ${DECKS:-03 04 06 07 08 09 11 12}; do
  f=$(ls ${n}-*.pptx); start=$(date +%s)
  nice -n 10 bash tools/.work/render.sh "$f" fix-$n > /dev/null 2>&1; echo "$n exit $? $(( $(date +%s) - start ))s" >> /home/administrator/.cache/humiq-recapture/fixes-1202/render.log
done
echo done >> /home/administrator/.cache/humiq-recapture/fixes-1202/render.log
