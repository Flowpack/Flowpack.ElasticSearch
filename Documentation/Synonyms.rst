=============
Synonym sets
=============

Since Elasticsearch 8.10, synonyms can be stored in the cluster with the `synonyms API`_ instead of a file on
every node. An analyzer refers to such a *synonym set* with ``synonyms_set`` instead of ``synonyms_path``.

This is allows to use synonyms on hosted clusters that do not allow files on the nodes.

Configuring synonym sets
========================

Configure the synonym sets per client. Each set is filled either from a file or from a list of rules::

	Flowpack:
	  ElasticSearch:
	    synonymSets:
	      default:                    # client name, see Flowpack.ElasticSearch.clients
	        my-synonyms:              # ID of the synonym set
	          file: 'resource://Vendor.Package/Private/Synonyms/synonyms.txt'
	        product-synonyms:
	          rules:
	            - 'car, automobile'
	            - 'i-pod, i pod => ipod'

The file uses the same format as a file referenced by ``synonyms_path``: one rule per line, terms separated by
commas, explicit mappings with ``=>``. Empty lines and lines starting with ``#`` are ignored. The file must be
UTF-8 encoded.

Using a synonym set in an index
===============================

Synonym sets can only be used at search time: Elasticsearch refuses to create an index that uses
``synonyms_set`` in an analyzer used for indexing. Add a separate search analyzer with the synonym filter and
set it as ``search_analyzer`` in the mapping::

	Flowpack:
	  ElasticSearch:
	    indexes:
	      default:
	        my-index:
	          settings:
	            analysis:
	              filter:
	                my_synonyms:
	                  type: 'synonym_graph'
	                  synonyms_set: 'my-synonyms'
	                  updateable: true
	              analyzer:
	                my_analyzer:
	                  tokenizer: 'standard'
	                  filter: ['lowercase']
	                my_search_analyzer:
	                  tokenizer: 'standard'
	                  filter: ['lowercase', 'my_synonyms']

and in the mapping of the field::

	analyzer: my_analyzer
	search_analyzer: my_search_analyzer

With ``updateable: true`` Elasticsearch reloads the search analyzer when the synonym set changes. The index does
not have to be rebuilt.

A synonym set must exist before an index using it is created, otherwise Elasticsearch refuses to create the index.

Commands
========

``./flow synonyms:update [--id <id>]``
	Replaces the rules of the configured synonym sets (or the given one) with the configured rules and creates
	missing sets. Elasticsearch reloads the search analyzers using the set.

``./flow synonyms:list``
	Lists the synonym sets in Elasticsearch with their rule count and whether they are configured.

``./flow synonyms:show <id>``
	Shows the rules of a synonym set.

``./flow synonyms:import <id> <file>``
	Fills a synonym set from a file without configuring it.

``./flow synonyms:delete <id>``
	Deletes a synonym set. Elasticsearch refuses this while an index uses the set.

All commands accept ``--client-name`` to use another client than ``default``.

The ``SynonymSetService`` offers the same operations for use in your own code. ``ensureConfigured()`` creates
the configured sets that are missing and leaves existing sets untouched, for example before building indices.

Snapshots
=========

Synonym sets are stored in a system index. Restoring the snapshot of an index does not restore the synonym sets
it uses. Run ``./flow synonyms:update`` after restoring.

.. _synonyms API: https://www.elastic.co/docs/api/doc/elasticsearch/group/endpoint-synonyms
