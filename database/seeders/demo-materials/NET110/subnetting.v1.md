# Subnetting basics

An IPv4 address has 32 bits. The prefix length says how many of them identify the network.

## Example

`192.168.10.0/24` leaves 8 host bits: 256 addresses, of which 254 are usable for hosts.

## Splitting a /24

Borrowing two host bits gives four /26 subnets of 64 addresses each: .0, .64, .128 and .192.
