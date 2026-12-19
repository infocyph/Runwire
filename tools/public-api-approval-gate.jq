def nonempty_string: type == "string" and length > 0;

if .schemaVersion != 1 or .baselineRevision != $baseline or .candidateRevision != $candidate
    or .propertyInventoryCompared != true or (.breaking | type) != "array" or (.changed | type) != "array"
    or ($risks | length) != 1 or ($risks[0] | type) != "array" then
    error("Invalid API audit identities or incomplete declaration inventory")
elif ($policy | length) != 1 or $policy[0].schemaVersion != 1 or $policy[0].baselineRevision != $baseline
    or ($policy[0].changes | type) != "array"
    or (all($policy[0].changes[]; (.approval | nonempty_string) and (.migration | nonempty_string)
        and (.delta | type == "object" and (.type | nonempty_string) and (.symbol | nonempty_string))) | not) then
    error("Invalid reviewed API deltas: require baseline, exact declarations, approval and migration references")
else
    (.breaking + [.changed[] | select(.type != "source_changed")] + $risks[0]) as $actual
    | ($policy[0].changes | map(.delta)) as $approved
    | {
        unexpected: ($actual - $approved),
        missing: ($approved - $actual),
        duplicateApprovals: ($approved | group_by(.) | map(select(length > 1) | .[0]))
    }
end
