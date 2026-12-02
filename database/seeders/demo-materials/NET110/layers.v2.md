# Network layers

Protocols are grouped into layers so each one can change without breaking the others.

## TCP/IP model

1. Link: frames on one network segment (Ethernet, Wi-Fi).
2. Internet: packets across networks (IP).
3. Transport: end-to-end delivery between processes (TCP, UDP).
4. Application: what programs speak (HTTP, DNS, SMTP).

## Encapsulation

Each layer wraps the data from the layer above in its own header:

```
# not a heading: this is inside a code block
[Ethernet header][IP header][TCP header][HTTP request]
```

## Ports

TCP and UDP use 16-bit port numbers. Well-known ports include 53 (DNS), 80 (HTTP) and 443 (HTTPS).
