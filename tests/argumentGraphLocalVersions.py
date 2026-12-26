#!/usr/bin/env python3
"""Exhaustive abstract check of lazy incoming-adjacency version witnesses.

No database, SQL/capture, authorization, cache or latency claim. Each graph
has a set of directed edges and a cache witnesses all vertices reachable
upward, including the subject itself even if there are no parents.
"""
from itertools import product


def upward_witness(edges, subject):
    nodes = {subject}
    frontier = [subject]
    while frontier:
        child = frontier.pop()
        for parent, target in edges:
            if target == child and parent not in nodes:
                nodes.add(parent)
                frontier.append(parent)
    return frozenset(nodes), frozenset(edge for edge in edges if edge[1] in nodes)


def graphs(n, loops):
    edges = [(p, c) for p, c in product(range(n), repeat=2) if loops or p != c]
    return edges, [frozenset(e for i, e in enumerate(edges) if mask >> i & 1)
                   for mask in range(1 << len(edges))]


def check():
    single = batch = reuse = refresh = 0
    for n, loops in ((4, False), (3, True)):
        edges, variants = graphs(n, loops)
        old_witnesses = {g: [upward_witness(g, s) for s in range(n)] for g in variants}
        for old in variants:
            for edge in edges:
                new = old ^ {edge}
                for subject, (nodes, before) in enumerate(old_witnesses[old]):
                    unchanged = edge[1] not in nodes
                    assert unchanged == ((nodes, before) == old_witnesses[new][subject])
                    single += 1
                    reuse += unchanged
                    refresh += not unchanged

    # All pairs of 3-node graphs, including cycles, self-edges, simultaneous
    # insertions/removals, empty old/new graphs and disconnected components.
    _, variants = graphs(3, True)
    witnesses = {g: [upward_witness(g, s) for s in range(3)] for g in variants}
    for old in variants:
        for new in variants:
            changed_nodes = {child for _, child in old ^ new}
            for subject, (nodes, before) in enumerate(witnesses[old]):
                unchanged = not (changed_nodes & nodes)
                assert unchanged == ((nodes, before) == witnesses[new][subject])
                batch += 1

    # Type changes have identical endpoint reachability but change the
    # associated incoming relation set. Version the child for both roles.
    before_typed = {(0, 1, 'pro')}
    after_typed = {(0, 1, 'con')}
    assert {child for _, child, _ in before_typed ^ after_typed} == {1}
    print(f'{single} single-edge checks ({reuse} reusable, {refresh} changed); '
          f'{batch} simultaneous-difference checks; no disagreements')


if __name__ == '__main__':
    check()
