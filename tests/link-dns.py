"""A name server that changes its mind, for tests/link.php. For every name under rebind.test the first question after an address gets
the first address (LINK_PUBLIC), every later one the second (LINK_PRIVATE). Everything else is passed to the resolver of Docker."""
import os, socket, struct, sys

first, later = os.environ.get("LINK_PUBLIC", "11.77.72.10"), os.environ.get("LINK_PRIVATE", "10.241.73.10")
seen = {}
s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
s.bind(("0.0.0.0", 53))
print("up", flush=True)
while True:
    data, who = s.recvfrom(4096)
    at, labels = 12, []
    while at < len(data) and data[at]:
        labels.append(data[at + 1:at + 1 + data[at]].decode("latin1"))
        at += 1 + data[at]
    name = ".".join(labels).lower()
    kind = struct.unpack(">H", data[at + 1:at + 3])[0]
    if not name.endswith("rebind.test"):
        up = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        up.settimeout(3)
        try:
            up.sendto(data, ("127.0.0.11", 53))
            s.sendto(up.recvfrom(4096)[0], who)
        except OSError:
            pass
        continue
    question = data[12:at + 5]
    answer = b""
    if kind == 1:
        seen[name] = seen.get(name, 0) + 1
        address = first if seen[name] == 1 else later
        print(f"{name} asked {seen[name]} -> {address}", flush=True)
        answer = b"\xc0\x0c" + struct.pack(">HHIH", 1, 1, 0, 4) + socket.inet_aton(address)
    s.sendto(data[:2] + b"\x81\x80" + struct.pack(">HHHH", 1, 1 if answer else 0, 0, 0) + question + answer, who)
