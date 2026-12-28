package main

import (
	"crypto/sha1"
	"encoding/json"
	"fmt"
)

// The drafts of this program among all UUIDs. Changing it would give every draft another id, and make second copies.
var namespace = [16]byte{0x7b, 0x0c, 0x5f, 0x52, 0x1d, 0x6e, 0x4c, 0x0b, 0x9a, 0x43, 0x2e, 0x88, 0xf1, 0x35, 0x60, 0xd7}

// draftID makes the id from what the draft is, so that writing it again finds the same one (UUID version 5).
func draftID(parts ...string) string {
	name, _ := json.Marshal(parts) // A list of strings always has a JSON form.
	sum := sha1.Sum(append(namespace[:], name...))
	id := sum[:16]
	id[6] = id[6]&0x0f | 0x50
	id[8] = id[8]&0x3f | 0x80
	return fmt.Sprintf("%x-%x-%x-%x-%x", id[:4], id[4:6], id[6:8], id[8:10], id[10:])
}
