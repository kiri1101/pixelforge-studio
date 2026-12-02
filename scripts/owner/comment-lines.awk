/^\+\+\+ b\// { file = substr($2, 3); next }
/^\+/ && file ~ /\.(php|ts|vue|js|sh)$/ {
  line = substr($0, 2)
  prose = 0
  if (line ~ /^[ \t]*\/\//) prose = 1
  if (line ~ /^[ \t]*\/\*([^*]|$)/) prose = 1
  if (line ~ /^[ \t]*#([^[!]|$)/) prose = 1
  if (line ~ /^[ \t]*\/\*\*[ \t]+[^@ \t*]/) prose = 1
  if (line ~ /^[ \t]*\*[ \t]+[^@ \t}]/ && line !~ /^[ \t]*\*[ \t]+[A-Za-z_]+[?]?:[ \t]*([^ \t]+$|[^ \t]*[<{|])/ && line !~ /^[ \t]*\*[ \t]*\//) prose = 1
  if (line ~ /[;{})][ \t]+\/\/[ \t]/) prose = 1
  if (prose) print file "\t" line
}
